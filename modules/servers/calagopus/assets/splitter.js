/*
 * Calagopus server splitter (WHMCS client area). No dependencies.
 *
 * Everything shown comes from the JSON in #cgs-root[data-state] and is written with
 * textContent or element properties, never as HTML. The checks here only give instant
 * feedback; the server validates every save again.
 */
(function (global) {
  'use strict';

  var COLORS = ['#4e79a7', '#d9772b', '#4f9a45', '#c4504f', '#8a67a8', '#2f8f91', '#9a7b1f', '#7d6a5c', '#5b6fbf', '#b0577f'];
  var NAME_RE;
  try {
    NAME_RE = new RegExp("^[\\p{L}\\p{N}][\\p{L}\\p{M}\\p{N} ._\\-+#()\\[\\]!:,'&@]{2,63}$", 'u');
  } catch (e) {
    NAME_RE = /^.{3,64}$/;
  }

  // ─── Logic (no DOM; also used by the tests) ────────────────────────────────

  function toInt(value) {
    var text = String(value === null || value === undefined ? '' : value).trim();
    return /^[0-9]{1,9}$/.test(text) ? parseInt(text, 10) : null;
  }

  function cleanName(name) {
    return String(name).replace(/\s+/g, ' ').trim();
  }

  function makeRows(state) {
    return state.servers.map(function (server, index) {
      return {
        key: 's' + index,
        color: index,
        id: server.id,
        orig: server,
        name: server.name,
        memory: String(server.memory),
        disk: String(server.disk),
        nest: server.nest,
        egg: server.egg,
        editing: false,
        deleted: false
      };
    });
  }

  function findEgg(state, eggId) {
    for (var i = 0; i < state.nests.length; i++) {
      for (var j = 0; j < state.nests[i].eggs.length; j++) {
        if (state.nests[i].eggs[j].uuid === eggId) {
          return { nest: state.nests[i], egg: state.nests[i].eggs[j] };
        }
      }
    }
    return null;
  }

  // Nests and eggs offered for one row: the catalog, plus the server's current type if it
  // is not (or no longer) in the catalog, so an existing server can always keep what it has.
  function nestsFor(state, row) {
    var nests = state.nests.map(function (nest) {
      return { uuid: nest.uuid, name: nest.name, eggs: nest.eggs.slice() };
    });
    if (row.orig && !findEgg(state, row.orig.egg)) {
      var current = { uuid: row.orig.egg, name: row.orig.eggName };
      var home = null;
      nests.forEach(function (nest) {
        if (nest.uuid === row.orig.nest) {
          home = nest;
        }
      });
      if (home) {
        home.eggs.unshift(current);
      } else {
        nests.unshift({ uuid: row.orig.nest, name: row.orig.nestName, eggs: [current] });
      }
    }
    return nests;
  }

  function rowChanged(row) {
    if (!row.orig || row.deleted) {
      return true;
    }
    return row.name !== row.orig.name || toInt(row.memory) !== row.orig.memory ||
      toInt(row.disk) !== row.orig.disk || row.egg !== row.orig.egg;
  }

  function rowErrors(state, row) {
    var errors = {};
    if (row.deleted) {
      return errors;
    }

    if ((!row.orig || row.name !== row.orig.name) && !NAME_RE.test(cleanName(row.name))) {
      errors.name = state.nameHelp;
    }

    ['memory', 'disk'].forEach(function (resource) {
      var value = toInt(row[resource]);
      var changed = !row.orig || value !== row.orig[resource];
      var minimum = changed ? state.min[resource] : 1;
      if (value === null) {
        errors[resource] = 'Enter a whole number of MB.';
      } else if (value < minimum) {
        errors[resource] = 'At least ' + minimum + ' MB.';
      } else if (value > state.pool[resource]) {
        errors[resource] = 'More than your plan includes.';
      }
    });

    var disk = toInt(row.disk);
    if (row.orig && !errors.disk && disk !== null && disk < row.orig.disk) {
      if (row.orig.diskUsed === null || row.orig.diskUsed === undefined) {
        errors.disk = 'Disk usage is not available right now, so disk cannot be reduced.';
      } else if (disk < row.orig.diskUsed) {
        errors.disk = 'Already uses ' + row.orig.diskUsed + ' MB.';
      }
    }

    if ((!row.orig || row.egg !== row.orig.egg) && !findEgg(state, row.egg)) {
      errors.egg = 'Choose a server type.';
    }

    return errors;
  }

  // Totals, whether anything changed, and whether the staged changes can be saved.
  function summarize(state, rows, primaryId) {
    var result = {
      memory: { total: 0, pool: state.pool.memory },
      disk: { total: 0, pool: state.pool.disk },
      count: 0,
      added: 0,
      dirty: false,
      rowErrors: {},
      problems: []
    };
    var origPrimary = null;

    rows.forEach(function (row) {
      if (row.orig && row.orig.primary) {
        origPrimary = row.orig.id;
      }
      if (rowChanged(row)) {
        result.dirty = true;
      }
      if (row.deleted) {
        return;
      }
      result.count++;
      if (!row.orig) {
        result.added++;
      }
      result.memory.total += toInt(row.memory) || 0;
      result.disk.total += toInt(row.disk) || 0;

      var errors = rowErrors(state, row);
      if (Object.keys(errors).length) {
        result.rowErrors[row.key] = errors;
      }
    });

    if (primaryId !== origPrimary) {
      result.dirty = true;
    }

    ['memory', 'disk'].forEach(function (resource) {
      var part = result[resource];
      part.free = Math.max(0, part.pool - part.total);
      part.over = Math.max(0, part.total - part.pool);
      if (part.over) {
        result.problems.push((resource === 'memory' ? 'Memory' : 'Disk') + ' is over by ' + part.over + ' MB.');
      }
    });
    if (result.added && result.count > state.maxServers) {
      result.problems.push('You can have at most ' + state.maxServers + ' servers.');
    }
    if (Object.keys(result.rowErrors).length) {
      result.problems.push('Fix the fields marked below.');
    }

    result.valid = result.problems.length === 0;
    return result;
  }

  function buildPayload(state, rows, primaryId) {
    var servers = [];
    var deleted = [];
    var keys = [];
    rows.forEach(function (row) {
      if (row.deleted) {
        if (row.id) {
          deleted.push(row.id);
        }
        return;
      }
      keys.push(row.key);
      servers.push({
        id: row.id,
        name: row.orig && row.name === row.orig.name ? row.name : cleanName(row.name),
        memory: toInt(row.memory),
        disk: toInt(row.disk),
        egg: row.egg
      });
    });
    return { payload: { rev: state.rev, primary: primaryId, servers: servers, 'delete': deleted }, keys: keys };
  }

  // base64url of the UTF-8 JSON: only [A-Za-z0-9_-] goes over the wire.
  function encodePayload(payload) {
    var json = JSON.stringify(payload);
    var binary = '';
    if (typeof TextEncoder !== 'undefined') {
      var bytes = new TextEncoder().encode(json);
      for (var i = 0; i < bytes.length; i++) {
        binary += String.fromCharCode(bytes[i]);
      }
    } else {
      binary = unescape(encodeURIComponent(json));
    }
    var encode = typeof btoa === 'function' ? btoa : function (text) {
      return Buffer.from(text, 'binary').toString('base64');
    };
    return encode(binary).replace(/\+/g, '-').replace(/\//g, '_').replace(/=+$/, '');
  }

  var logic = {
    toInt: toInt,
    cleanName: cleanName,
    makeRows: makeRows,
    findEgg: findEgg,
    nestsFor: nestsFor,
    rowChanged: rowChanged,
    rowErrors: rowErrors,
    summarize: summarize,
    buildPayload: buildPayload,
    encodePayload: encodePayload
  };

  if (typeof module !== 'undefined' && module.exports) {
    module.exports = logic;
  }

  // ─── Page ──────────────────────────────────────────────────────────────────

  var doc = global.document;
  var root = doc ? doc.getElementById('cgs-root') : null;
  if (!root || root.getAttribute('data-cgs-ready')) {
    return;
  }

  root.setAttribute('data-cgs-ready', '1');

  // The module's block in the product page: the server details WHMCS rendered, and (until
  // the splitter moves to a tab of its own) the splitter.
  var home = root.parentNode && root.parentNode.nodeType === 1 ? root.parentNode : null;
  var tabbed = false;

  // Never fail silently: say so in the page, with a short reason support can work with.
  function failed(reason) {
    clear(root);
    root.appendChild(el('span', 'cgs-bad', 'The server splitter could not start (' + reason +
      '). Reload the page; if this message stays, contact support.'));
  }

  // The state is JSON in <script type="application/json" id="cgs-state"> (in the preview and
  // the tests: in the root's data-state attribute). Depending on what WHMCS does to template
  // variables it arrives as plain JSON, HTML-encoded or encoded twice, so HTML encoding is
  // taken off until the text parses. Strings inside the JSON never hold a real & (PHP writes
  // it as a JSON unicode escape), so this cannot change any value.
  function readState() {
    var holder = doc.getElementById('cgs-state');
    var text = holder ? holder.textContent : root.getAttribute('data-state');
    var problem = '';
    text = String(text === null || text === undefined ? '' : text).trim();
    for (var pass = 0; pass < 3; pass++) {
      try {
        return { state: JSON.parse(text) };
      } catch (e) {
        problem = String(e && e.message ? e.message : e).slice(0, 120);
      }
      var plain = text.replace(/&(quot|amp|lt|gt|#0?39);/g, function (all, name) {
        return { quot: '"', amp: '&', lt: '<', gt: '>' }[name] || "'";
      });
      if (plain === text) {
        break;
      }
      text = plain;
    }
    return { problem: (holder ? 'page data' : 'attribute') + ' of ' + text.length + ' characters: ' + problem };
  }

  var read = readState();
  var state = read.state;
  if (read.problem) {
    failed('its data could not be read, ' + read.problem);
    return;
  }
  if (!state || !state.servers || !state.servers.length) {
    failed('no servers were listed');
    return;
  }

  var rows = [];
  var primaryId = null;
  var selected = null;
  var newCount = 0;
  var saving = false;
  var asking = null;       // key of the row whose Delete waits for "Yes, delete"
  var confirming = false;  // Save was pressed with deletions staged; waits for "Delete and save"
  var armedAt = 0;         // when the current question appeared
  var notice = null;       // {text, bad} shown until the next change
  var serverErrors = {};   // row key -> {field: message}, from the last refused save
  var ui = {};

  function el(tag, className, text) {
    var node = doc.createElement(tag);
    if (className) {
      node.className = className;
    }
    if (text !== undefined && text !== null) {
      node.textContent = text;
    }
    return node;
  }

  function clear(node) {
    while (node.firstChild) {
      node.removeChild(node.firstChild);
    }
  }

  function link(text, handler, className) {
    var a = el('a', className || '', text);
    a.href = '#';
    a.setAttribute('role', 'button');
    a.addEventListener('click', function (event) {
      event.preventDefault();
      if (!saving) {
        handler();
      }
    });
    return a;
  }

  function loadState(next) {
    state = next;
    rows = makeRows(state);
    primaryId = null;
    rows.forEach(function (row) {
      if (row.orig.primary) {
        primaryId = row.id;
      }
    });
    selected = null;
    serverErrors = {};
    asking = null;
    confirming = false;
  }

  function rowByKey(key) {
    for (var i = 0; i < rows.length; i++) {
      if (rows[i].key === key) {
        return rows[i];
      }
    }
    return null;
  }

  function displayName(row) {
    return cleanName(row.name) || 'New server';
  }

  function colorOf(row) {
    return COLORS[row.color % COLORS.length];
  }

  function touched() {
    notice = null;
    serverErrors = {};
    confirming = false;
  }

  // A question accepts its answer only half a second after it appeared, so a double click
  // on Delete or Save cannot answer it as well.
  function armed() {
    var passed = Date.now() - armedAt;
    return passed < 0 || passed >= 500;
  }

  function doomedNames() {
    return rows.filter(function (row) {
      return row.deleted && row.id;
    }).map(function (row) {
      return '"' + row.orig.name + '"';
    });
  }

  // ─── Actions ───────────────────────────────────────────────────────────────

  function startEdit(row) {
    if (row.deleted || (row.orig && row.orig.locked)) {
      return;
    }
    row.editing = true;
    selected = row.key;
    renderTable();
    var input = row.els && row.els.nameInput;
    if (input) {
      input.focus();
    }
  }

  function cancelEdit(row) {
    touched();
    if (!row.orig) {
      rows.splice(rows.indexOf(row), 1);
      if (selected === row.key) {
        selected = null;
      }
    } else {
      row.name = row.orig.name;
      row.memory = String(row.orig.memory);
      row.disk = String(row.orig.disk);
      row.nest = row.orig.nest;
      row.egg = row.orig.egg;
      row.editing = false;
    }
    renderTable();
  }

  function addRow() {
    touched();
    var sum = summarize(state, rows, primaryId);
    var template = null;
    rows.forEach(function (row) {
      if (row.id === primaryId && findEgg(state, row.egg)) {
        template = findEgg(state, row.egg);
      }
    });
    if (!template && state.nests.length) {
      template = { nest: state.nests[0], egg: state.nests[0].eggs[0] };
    }
    if (!template) {
      return;
    }

    newCount++;
    var row = {
      key: 'n' + newCount,
      color: state.servers.length + newCount - 1,
      id: null,
      orig: null,
      name: '',
      memory: sum.memory.free ? String(sum.memory.free) : '',
      disk: sum.disk.free ? String(sum.disk.free) : '',
      nest: template.nest.uuid,
      egg: template.egg.uuid,
      editing: true,
      deleted: false
    };
    rows.push(row);
    selected = row.key;
    renderTable();
    if (row.els && row.els.nameInput) {
      row.els.nameInput.focus();
    }
  }

  // First confirmation: the row asks before it is marked. The second comes when saving.
  function askDelete(row) {
    asking = row.key;
    armedAt = Date.now();
    renderTable();
    if (row.els && row.els.keep) {
      row.els.keep.focus();
    }
  }

  function setDeleted(row, deleted) {
    touched();
    if (asking === row.key) {
      asking = null;
    }
    row.deleted = deleted;
    // A restored row that still has typed changes goes back into edit mode, so they are visible.
    row.editing = deleted ? false : rowChanged(row);
    renderTable();
  }

  function makePrimary(row) {
    touched();
    primaryId = row.id;
    renderTable();
  }

  function discard() {
    notice = null;
    loadState(state);
    renderTable();
  }

  function select(key) {
    if (selected !== key) {
      selected = key;
      markSelected();
      renderInfo(summarize(state, rows, primaryId));
    }
  }

  // A change of selection only switches classes. The bars are not rebuilt for it, so the
  // part under the pointer, or holding keyboard focus, stays the same element.
  function markSelected() {
    ['memory', 'disk'].forEach(function (resource) {
      var parts = ui.bars[resource].childNodes;
      for (var i = 0; i < parts.length; i++) {
        var key = parts[i].getAttribute('data-key');
        parts[i].className = (key === 'free' ? 'cgs-free' : 'cgs-seg') + (key === selected ? ' cgs-sel' : '');
      }
    });
    rows.forEach(function (row) {
      if (row.els) {
        row.els.tr.className = (row.deleted ? 'cgs-deleted ' : '') + (row.key === selected ? 'cgs-sel' : '');
      }
    });
  }

  // ─── Rendering ─────────────────────────────────────────────────────────────

  function build() {
    clear(root);

    var head = el('div', 'cgs-head');
    ui.title = el('span', 'cgs-title', 'Split server');
    head.appendChild(ui.title);
    ui.plan = el('span', 'cgs-muted');
    head.appendChild(ui.plan);
    root.appendChild(head);

    ui.bars = {};
    ui.sums = {};
    [['memory', 'Memory'], ['disk', 'Disk']].forEach(function (pair) {
      var line = el('div', 'cgs-barrow');
      line.appendChild(el('span', 'cgs-barlabel', pair[1]));
      ui.bars[pair[0]] = el('div', 'cgs-bar');
      line.appendChild(ui.bars[pair[0]]);
      ui.sums[pair[0]] = el('span', 'cgs-barsum');
      line.appendChild(ui.sums[pair[0]]);
      root.appendChild(line);
    });

    ui.info = el('div', 'cgs-info');
    ui.info.setAttribute('aria-live', 'polite');
    root.appendChild(ui.info);

    var table = el('table', 'cgs-table');
    var thead = el('thead');
    var tr = el('tr');
    ['Name', 'RAM', 'Disk', 'Nest - Egg', ''].forEach(function (title) {
      tr.appendChild(el('th', '', title));
    });
    thead.appendChild(tr);
    table.appendChild(thead);
    ui.tbody = el('tbody');
    table.appendChild(ui.tbody);
    root.appendChild(table);

    var foot = el('div', 'cgs-foot');
    ui.add = link('+ Add server', addRow);
    foot.appendChild(ui.add);
    ui.save = el('button', 'btn btn-primary btn-sm cgs-save', 'Save changes');
    ui.save.type = 'button';
    ui.save.addEventListener('click', function () {
      save(false);
    });
    foot.appendChild(ui.save);
    ui.discard = link('Discard changes', discard);
    foot.appendChild(ui.discard);
    ui.status = el('span', 'cgs-status');
    ui.status.setAttribute('role', 'status');
    foot.appendChild(ui.status);
    // Second confirmation, shown after Save is pressed with deletions staged. It sits away
    // from the Save button on purpose.
    ui.confirm = el('span', 'cgs-confirm');
    ui.confirm.appendChild(link('Delete and save', function () {
      if (confirming && armed()) {
        save(true);
      }
    }, 'cgs-bad'));
    ui.confirm.appendChild(doc.createTextNode(' · '));
    ui.confirmNo = link('Cancel', function () {
      confirming = false;
      refresh();
    });
    ui.confirm.appendChild(ui.confirmNo);
    foot.appendChild(ui.confirm);
    root.appendChild(foot);
  }

  function field(row, resource, label) {
    var input = el('input', 'form-control form-control-sm input-sm cgs-in cgs-num');
    input.type = 'number';
    input.min = '1';
    input.step = '1';
    input.setAttribute('inputmode', 'numeric');
    input.setAttribute('aria-label', label + ' in MB');
    input.value = row[resource];
    input.addEventListener('input', function () {
      row[resource] = input.value;
      touched();
      refresh();
    });
    return input;
  }

  function fillEggs(row, eggSelect) {
    clear(eggSelect);
    nestsFor(state, row).forEach(function (nest) {
      if (nest.uuid !== row.nest) {
        return;
      }
      nest.eggs.forEach(function (egg) {
        var option = el('option', '', egg.name);
        option.value = egg.uuid;
        eggSelect.appendChild(option);
      });
    });
    // Select the row's egg; when it is not in this nest (the nest was just changed), the first one.
    var index = 0;
    for (var i = 0; i < eggSelect.options.length; i++) {
      if (eggSelect.options[i].value === row.egg) {
        index = i;
      }
    }
    if (eggSelect.options.length) {
      eggSelect.selectedIndex = index;
      row.egg = eggSelect.options[index].value;
    }
  }

  function renderRow(row) {
    var tr = el('tr');
    var locked = row.orig ? row.orig.locked : null;
    var isPrimary = row.id !== null && row.id === primaryId;
    row.els = { tr: tr, errors: {} };
    tr.addEventListener('click', function () {
      select(row.key);
    });

    function cell(label) {
      var td = el('td');
      td.setAttribute('data-label', label);
      tr.appendChild(td);
      return td;
    }
    function errorLine(td, name) {
      row.els.errors[name] = el('div', 'cgs-err');
      td.appendChild(row.els.errors[name]);
    }

    // Name
    var td = cell('Name');
    var swatch = el('span', 'cgs-swatch');
    swatch.style.backgroundColor = colorOf(row);
    td.appendChild(swatch);
    if (row.editing) {
      var nameInput = el('input', 'form-control form-control-sm input-sm cgs-in cgs-nameinput');
      nameInput.type = 'text';
      nameInput.maxLength = 64;
      nameInput.placeholder = 'Server name';
      nameInput.setAttribute('aria-label', 'Server name');
      nameInput.value = row.name;
      nameInput.addEventListener('input', function () {
        row.name = nameInput.value;
        touched();
        refresh();
      });
      td.appendChild(nameInput);
      row.els.nameInput = nameInput;
    } else {
      td.appendChild(el('span', 'cgs-nametext', row.name));
    }
    if (isPrimary) {
      td.appendChild(el('span', 'cgs-tag', 'Primary'));
    }
    if (locked) {
      td.appendChild(el('span', 'cgs-tag cgs-bad', locked === 'suspended' ? 'Suspended' : 'Transferring'));
    }
    if (row.orig && row.orig.address) {
      td.appendChild(el('div', 'cgs-sub', row.orig.address));
    }
    errorLine(td, 'name');
    errorLine(td, 'row');

    // RAM
    td = cell('RAM');
    if (row.editing) {
      td.appendChild(field(row, 'memory', 'Memory'));
      td.appendChild(el('span', 'cgs-unit', ' MB'));
    } else {
      td.appendChild(doc.createTextNode(row.memory + ' MB'));
    }
    errorLine(td, 'memory');

    // Disk
    td = cell('Disk');
    if (row.editing) {
      td.appendChild(field(row, 'disk', 'Disk'));
      td.appendChild(el('span', 'cgs-unit', ' MB'));
    } else {
      td.appendChild(doc.createTextNode(row.disk + ' MB'));
    }
    if (row.orig && row.orig.diskUsed !== null && row.orig.diskUsed !== undefined) {
      td.appendChild(el('div', 'cgs-sub', row.orig.diskUsed + ' MB used'));
    }
    errorLine(td, 'disk');

    // Nest - Egg
    td = cell('Nest - Egg');
    if (row.editing) {
      var nestSelect = el('select', 'form-control form-control-sm input-sm cgs-in');
      var eggSelect = el('select', 'form-control form-control-sm input-sm cgs-in');
      nestSelect.setAttribute('aria-label', 'Nest');
      eggSelect.setAttribute('aria-label', 'Egg');
      nestsFor(state, row).forEach(function (nest) {
        var option = el('option', '', nest.name);
        option.value = nest.uuid;
        nestSelect.appendChild(option);
      });
      nestSelect.value = row.nest;
      fillEggs(row, eggSelect);
      nestSelect.addEventListener('change', function () {
        row.nest = nestSelect.value;
        row.egg = '';
        fillEggs(row, eggSelect);
        touched();
        refresh();
      });
      eggSelect.addEventListener('change', function () {
        row.egg = eggSelect.value;
        touched();
        refresh();
      });
      td.appendChild(nestSelect);
      td.appendChild(doc.createTextNode(' '));
      td.appendChild(eggSelect);
      row.els.eggNote = el('div', 'cgs-sub');
      td.appendChild(row.els.eggNote);
    } else {
      var type = findEgg(state, row.egg);
      td.appendChild(doc.createTextNode(type && (!row.orig || row.egg !== row.orig.egg)
        ? type.nest.name + ' - ' + type.egg.name
        : (row.orig ? row.orig.nestName + ' - ' + row.orig.eggName : '')));
    }
    errorLine(td, 'egg');

    // Actions
    td = cell('');
    td.className = 'cgs-actions';
    function action(text, handler) {
      if (td.childNodes.length) {
        td.appendChild(doc.createTextNode(' · '));
      }
      td.appendChild(link(text, handler));
    }
    var deletable = row.orig && !row.orig.primary && !isPrimary;
    if (row.deleted) {
      action('Undo', function () {
        setDeleted(row, false);
      });
    } else if (!locked && deletable && asking === row.key) {
      td.appendChild(el('div', 'cgs-ask', 'Delete this server?'));
      td.appendChild(link('Yes, delete', function () {
        if (armed()) {
          setDeleted(row, true);
        }
      }, 'cgs-bad'));
      td.appendChild(doc.createTextNode(' · '));
      row.els.keep = link('No, keep it', function () {
        asking = null;
        renderTable();
      });
      td.appendChild(row.els.keep);
    } else if (!locked) {
      if (row.editing) {
        action(row.orig ? 'Cancel' : 'Remove', function () {
          cancelEdit(row);
        });
      } else {
        action('Edit', function () {
          startEdit(row);
        });
      }
      if (deletable) {
        action('Delete', function () {
          askDelete(row);
        });
      }
      if (row.orig && !isPrimary) {
        action('Make primary', function () {
          makePrimary(row);
        });
      }
    }

    return tr;
  }

  function renderTable() {
    clear(ui.tbody);
    rows.forEach(function (row) {
      ui.tbody.appendChild(renderRow(row));
    });
    refresh();
  }

  function renderBar(resource, sum) {
    var bar = ui.bars[resource];
    var part = sum[resource];
    // Rebuilt when sizes, names or the list of servers change (never for a selection change,
    // see markSelected). Nothing here may fire an event that renders again.
    clear(bar);

    rows.forEach(function (row) {
      var value = toInt(row[resource]) || 0;
      if (row.deleted || value <= 0) {
        return;
      }
      var seg = el('div', 'cgs-seg');
      seg.style.flex = value + ' 1 0px';
      seg.style.backgroundColor = colorOf(row);
      seg.tabIndex = 0;
      seg.setAttribute('role', 'button');
      seg.setAttribute('data-key', row.key);
      seg.title = displayName(row) + ': ' + value + ' MB';
      if (resource === 'disk' && row.orig && row.orig.diskUsed) {
        var used = el('span', 'cgs-used');
        used.style.width = Math.min(100, Math.round(row.orig.diskUsed / value * 100)) + '%';
        seg.appendChild(used);
      }
      seg.appendChild(el('span', 'cgs-segtext', displayName(row)));
      seg.addEventListener('mouseenter', function () {
        select(row.key);
      });
      seg.addEventListener('focus', function () {
        select(row.key);
      });
      seg.addEventListener('click', function () {
        select(row.key);
      });
      seg.addEventListener('keydown', function (event) {
        if (event.key === 'Enter' && !saving) {
          startEdit(row);
        }
      });
      bar.appendChild(seg);
    });

    if (part.free > 0) {
      var free = el('div', 'cgs-free');
      free.setAttribute('data-key', 'free');
      free.style.flex = part.free + ' 1 0px';
      free.title = 'Free: ' + part.free + ' MB';
      free.appendChild(el('span', 'cgs-segtext', 'Free'));
      free.addEventListener('mouseenter', function () {
        select('free');
      });
      free.addEventListener('click', function () {
        select('free');
      });
      bar.appendChild(free);
    }

    bar.className = 'cgs-bar' + (part.over ? ' cgs-over' : '');
    ui.sums[resource].className = 'cgs-barsum' + (part.over ? ' cgs-bad' : '');
    ui.sums[resource].textContent = part.over
      ? 'Over by ' + part.over + ' MB'
      : part.total + ' / ' + part.pool + ' MB' + (part.free ? ' · ' + part.free + ' MB free' : '');
  }

  function renderInfo(sum) {
    clear(ui.info);
    if (selected === 'free') {
      ui.info.appendChild(doc.createTextNode('Free: ' + sum.memory.free + ' MB memory · ' + sum.disk.free + ' MB disk'));
      if (sum.count < state.maxServers) {
        ui.info.appendChild(doc.createTextNode(' · '));
        ui.info.appendChild(link('Add server', addRow));
      }
      return;
    }

    var row = selected ? rowByKey(selected) : null;
    if (!row || row.deleted) {
      ui.info.appendChild(el('span', 'cgs-muted', 'Select a part of a bar to see the server.'));
      return;
    }

    var swatch = el('span', 'cgs-swatch');
    swatch.style.backgroundColor = colorOf(row);
    ui.info.appendChild(swatch);
    ui.info.appendChild(el('strong', '', displayName(row)));
    var text = ' · ' + (toInt(row.memory) || 0) + ' MB memory · ' + (toInt(row.disk) || 0) + ' MB disk';
    if (row.orig && row.orig.diskUsed !== null && row.orig.diskUsed !== undefined) {
      text += ' (' + row.orig.diskUsed + ' MB used)';
    }
    if (row.orig && row.orig.address) {
      text += ' · ' + row.orig.address;
    }
    ui.info.appendChild(doc.createTextNode(text));
    if (!row.editing && !(row.orig && row.orig.locked)) {
      ui.info.appendChild(doc.createTextNode(' · '));
      ui.info.appendChild(link('Edit', function () {
        startEdit(row);
      }));
    }
  }

  // Everything that depends on what is typed: bars, messages, button state. The table's
  // inputs are left alone so typing never loses focus.
  function refresh() {
    var sum = summarize(state, rows, primaryId);

    ui.plan.textContent = 'Plan: ' + state.plan.memory + ' MB memory · ' + state.plan.disk + ' MB disk';
    renderBar('memory', sum);
    renderBar('disk', sum);
    markSelected();
    renderInfo(sum);

    rows.forEach(function (row) {
      if (!row.els) {
        return;
      }
      var errors = sum.rowErrors[row.key] || {};
      var fromServer = serverErrors[row.key] || {};
      ['name', 'memory', 'disk', 'egg', 'row'].forEach(function (name) {
        row.els.errors[name].textContent = errors[name] || fromServer[name] || '';
      });
      if (row.els.eggNote) {
        row.els.eggNote.textContent = row.orig && row.egg !== row.orig.egg
          ? 'Existing files are kept. Reinstall the server in the panel if the new type needs its own files.'
          : '';
      }
    });

    var doomed = confirming && !saving && sum.dirty && sum.valid ? doomedNames() : [];
    confirming = doomed.length > 0;

    ui.add.style.display = sum.count < state.maxServers ? '' : 'none';
    ui.save.disabled = saving || confirming || !sum.dirty || !sum.valid;
    ui.discard.style.display = sum.dirty && !saving ? '' : 'none';
    ui.confirm.style.display = confirming ? '' : 'none';

    var message = '';
    var bad = false;
    if (saving) {
      message = 'Saving…';
    } else if (confirming) {
      message = 'This permanently deletes ' + doomed.join(', ') + ' with all ' +
        (doomed.length === 1 ? 'its' : 'their') + ' files and backups. It cannot be undone.';
      bad = true;
    } else if (notice) {
      message = notice.text;
      bad = notice.bad;
    } else if (sum.dirty && !sum.valid) {
      message = sum.problems.join(' ');
      bad = true;
    } else if (sum.dirty) {
      message = 'Unsaved changes.';
    } else if (sum.count >= state.maxServers) {
      message = 'Maximum of ' + state.maxServers + ' servers reached.';
    }
    ui.status.textContent = message;
    ui.status.className = 'cgs-status' + (bad ? ' cgs-bad' : '');
  }

  // ─── Saving ────────────────────────────────────────────────────────────────

  function save(confirmed) {
    var sum = summarize(state, rows, primaryId);
    if (saving || !sum.dirty || !sum.valid) {
      return;
    }

    // Deleting servers is asked about in the page (not with a browser dialog, which a
    // browser may suppress): the first press of Save only shows the question.
    if (confirmed !== true && doomedNames().length) {
      confirming = true;
      armedAt = Date.now();
      refresh();
      ui.confirmNo.focus();
      return;
    }
    confirming = false;

    var built = buildPayload(state, rows, primaryId);
    var body = 'action=productdetails&id=' + encodeURIComponent(state.serviceId) +
      '&modop=custom&a=splitterSave' +
      '&token=' + encodeURIComponent(state.token || '') +
      '&splitter_token=' + encodeURIComponent(state.csrf || '') +
      '&payload=' + encodePayload(built.payload);
    var url = /clientarea\.php$/.test(global.location.pathname) ? global.location.pathname : 'clientarea.php';

    saving = true;
    notice = null;
    serverErrors = {};
    refresh();

    global.fetch(url, {
      method: 'POST',
      credentials: 'same-origin',
      headers: {
        'Content-Type': 'application/x-www-form-urlencoded; charset=UTF-8',
        'X-Requested-With': 'XMLHttpRequest',
        'Accept': 'application/json'
      },
      body: body
    }).then(function (response) {
      return response.text();
    }).then(function (text) {
      var data = JSON.parse(text);
      if (!data || typeof data !== 'object' || typeof data.ok !== 'boolean') {
        throw new Error('unexpected response');
      }
      saving = false;
      finished(data, built.keys);
    }).catch(function () {
      saving = false;
      notice = { text: 'The server did not answer as expected. Reload the page to see the current state before trying again.', bad: true };
      refresh();
    });
  }

  function finished(data, keys) {
    var messages = [];
    if (data.message) {
      messages.push(String(data.message));
    }

    if (data.state && data.state.servers && data.state.servers.length) {
      // The server sent the current state: show that, staged edits are dropped.
      loadState(data.state);
      refreshDetails();
      (data.errors || []).forEach(function (error) {
        messages.push(String(error.message));
      });
    } else {
      (data.errors || []).forEach(function (error) {
        var key = typeof error.row === 'number' ? keys[error.row] : null;
        if (key) {
          serverErrors[key] = serverErrors[key] || {};
          serverErrors[key][error.field || 'row'] = String(error.message);
        } else {
          messages.push(String(error.message));
        }
      });
      if (!data.ok && !messages.length) {
        messages.push('Fix the fields marked below.');
      }
    }

    notice = { text: messages.join(' '), bad: !data.ok };
    renderTable();
  }

  // ─── Place in the page ─────────────────────────────────────────────────────

  function hasClass(node, name) {
    return node.nodeType === 1 && (' ' + (node.className || '') + ' ').indexOf(' ' + name + ' ') >= 0;
  }

  function withoutState(className) {
    return String(className || '').split(/\s+/).filter(function (name) {
      return name && name !== 'active' && name !== 'show' && name !== 'in';
    }).join(' ');
  }

  // The splitter gets a tab of its own in the product page's tab bar (Bootstrap tabs, as the
  // WHMCS themes have): a link after the existing ones and a pane next to theirs, built like
  // the ones already there, so the theme's own script switches them. On a page without such
  // a tab bar the splitter stays where the template put it.
  function ownTab() {
    if (tabbed) {
      return;
    }
    var pane = root.parentNode;
    while (pane && !hasClass(pane, 'tab-pane')) {
      pane = pane.parentNode;
    }
    if (!pane || !pane.id || !pane.parentNode || pane.parentNode.nodeType !== 1) {
      return;
    }

    var link = null;
    var links = doc.getElementsByTagName('a');
    for (var i = 0; i < links.length && !link; i++) {
      if (links[i].getAttribute('href') === '#' + pane.id) {
        link = links[i];
      }
    }
    var item = link ? link.parentNode : null;
    if (!item || item.tagName !== 'LI' || !item.parentNode) {
      return;
    }

    var newLink = el('a', withoutState(link.className));
    newLink.href = '#cgs-tab';
    ['data-toggle', 'data-bs-toggle', 'role'].forEach(function (name) {
      var value = link.getAttribute(name);
      if (value !== null) {
        newLink.setAttribute(name, value);
      }
    });
    if (link.getElementsByTagName('i').length) {
      newLink.appendChild(el('i', 'fas fa-server fa-fw'));
      newLink.appendChild(doc.createTextNode(' '));
    }
    newLink.appendChild(doc.createTextNode('Split server'));
    var newItem = el('li', withoutState(item.className));
    newItem.appendChild(newLink);

    var newPane = el('div', withoutState(pane.className));
    newPane.id = 'cgs-tab';
    newPane.setAttribute('role', 'tabpanel');
    // Same wrappers as around the module's block, so spacing and alignment match.
    var holder = newPane;
    var wrappers = [];
    for (var node = root.parentNode; node && node !== pane; node = node.parentNode) {
      wrappers.unshift(node.className);
    }
    wrappers.forEach(function (className) {
      holder = holder.appendChild(el('div', className));
    });

    item.parentNode.appendChild(newItem);
    pane.parentNode.appendChild(newPane);
    holder.appendChild(root);
    tabbed = true;
    if (ui.title) {
      ui.title.style.display = 'none';
    }
  }

  function isDetail(node, exceptRoot) {
    return node !== exceptRoot && !(node.nodeType === 1 && (node.tagName === 'SCRIPT' || node.tagName === 'STYLE'));
  }

  // Shown when the server details could not be refreshed: better than details that are wrong.
  function staleNote() {
    if (home && !ui.stale) {
      ui.stale = el('div', 'cgs-muted', 'These details were changed in the server splitter. Reload the page to see the current ones.');
      home.insertBefore(ui.stale, home.firstChild);
    }
  }

  // The module's template wires its Copy button once, when the page loads; do the same for
  // one that was swapped in.
  function wireCopy(button) {
    button.addEventListener('click', function () {
      var clipboard = global.navigator && global.navigator.clipboard;
      if (clipboard) {
        clipboard.writeText(button.getAttribute('data-calagopus-copy')).then(function () {
          button.textContent = 'Copied';
          global.setTimeout(function () {
            button.textContent = 'Copy';
          }, 2000);
        });
      }
    });
  }

  // After a save the server details WHMCS rendered next to the splitter (name, address and
  // limits of the primary, the panel link) can be out of date, for example when another
  // server became the primary. WHMCS renders them, so the page is fetched again in the
  // background and that part is swapped in. Scripts in the answer are never inserted.
  function refreshDetails() {
    if (!home) {
      return;
    }
    if (!global.fetch || !global.DOMParser) {
      staleNote();
      return;
    }
    global.fetch(global.location.href, {
      credentials: 'same-origin',
      headers: { 'Accept': 'text/html' }
    }).then(function (response) {
      return response.text();
    }).then(function (html) {
      var fresh = new global.DOMParser().parseFromString(html, 'text/html');
      var freshRoot = fresh.getElementById('cgs-root');
      var source = freshRoot ? freshRoot.parentNode : null;
      if (!source) {
        throw new Error('the answer has no server details');
      }

      var i;
      var outgoing = [];
      var incoming = [];
      for (i = 0; i < home.childNodes.length; i++) {
        if (isDetail(home.childNodes[i], root)) {
          outgoing.push(home.childNodes[i]);
        }
      }
      for (i = 0; i < source.childNodes.length; i++) {
        if (isDetail(source.childNodes[i], freshRoot)) {
          incoming.push(doc.importNode(source.childNodes[i], true));
        }
      }
      incoming.forEach(function (node) {
        var scripts = node.nodeType === 1 ? node.getElementsByTagName('script') : [];
        for (var j = scripts.length - 1; j >= 0; j--) {
          scripts[j].parentNode.removeChild(scripts[j]);
        }
      });

      outgoing.forEach(function (node) {
        home.removeChild(node);
      });
      ui.stale = null;
      var before = home.firstChild;
      incoming.forEach(function (node) {
        home.insertBefore(node, before);
      });

      var buttons = home.getElementsByTagName('button');
      for (i = 0; i < buttons.length; i++) {
        if (buttons[i].getAttribute('data-calagopus-copy') !== null) {
          wireCopy(buttons[i]);
        }
      }
    }).catch(function () {
      staleNote();
    });
  }

  try {
    loadState(state);
    build();
    renderTable();
    try {
      ownTab();
      if (!tabbed && doc.readyState === 'loading' && doc.addEventListener) {
        // The tab bar may come later in the page than the module's block.
        doc.addEventListener('DOMContentLoaded', function () {
          try {
            ownTab();
          } catch (e) {
            // Stays where the template put it.
          }
        });
      }
    } catch (e) {
      // Stays where the template put it.
    }
  } catch (e) {
    failed('script error: ' + String(e && e.message ? e.message : e).slice(0, 160));
  }
})(typeof window !== 'undefined' ? window : globalThis);
