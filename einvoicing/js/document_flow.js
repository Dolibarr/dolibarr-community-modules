/* Copyright (C) 2026		John BOTELLA
 *
 * This program is free software; you can redistribute it and/or modify
 * it under the terms of the GNU General Public License as published by
 * the Free Software Foundation; either version 3 of the License, or
 * (at your option) any later version.
 *
 * This program is distributed in the hope that it will be useful,
 * but WITHOUT ANY WARRANTY; without even the implied warranty of
 * MERCHANTABILITY or FITNESS FOR A PARTICULAR PURPOSE.  See the
 * GNU General Public License for more details.
 *
 * You should have received a copy of the GNU General Public License
 * along with this program. If not, see <https://www.gnu.org/licenses/>.
 */

/*
 * Screen of a received invoice (document_flow.php): the product of a line changed in its cell, the lines
 * picked and their actions, the vendor chosen in a dialog, what the import writes in the buying prices of
 * the vendor (by line, and the rule of the vendor in a dialog). Everything the script needs is read from the
 * DOM, #flowscreen holding the address of the ajax calls, the token and the texts.
 */
// Loaded in the head of the page by llxHeader(): it starts once the page is there.
document.addEventListener('DOMContentLoaded', function () {
	'use strict';

	var screen = document.getElementById('flowscreen');
	if (!screen) {
		return;
	}
	var cfg = screen.dataset;

	/* ---------- Calls to the server ---------- */

	function post(action, data) {
		var body = new FormData();
		body.append('token', cfg.token);
		body.append('id', cfg.id);
		body.append('action', action);
		Object.keys(data || {}).forEach(function (key) {
			body.append(key, data[key]);
		});
		return fetch(cfg.ajaxUrl, {method: 'POST', body: body, credentials: 'same-origin'})
			.then(function (response) {
				return response.json().catch(function () {
					return {error: cfg.msgError + ' (' + response.status + ')'};
				});
			}, function () {
				return {error: cfg.msgError};
			});
	}

	/* ---------- Message after a change, a single one at a time ---------- */

	var toastTimer = null;
	function toast(message, isError, undo, retry) {
		var old = document.querySelector('.flowtoast');
		if (old) {
			old.remove();
		}
		clearTimeout(toastTimer);
		var box = document.createElement('div');
		box.className = 'flowtoast' + (isError ? ' flowtoasterror' : '');
		box.setAttribute('role', isError ? 'alert' : 'status');
		var text = document.createElement('span');
		text.textContent = message;
		box.appendChild(text);
		[[undo, cfg.msgUndo], [retry, cfg.msgRetry]].forEach(function (pair) {
			if (pair[0]) {
				var button = document.createElement('button');
				button.type = 'button';
				button.textContent = pair[1];
				button.addEventListener('click', function () {
					box.remove();
					pair[0]();
				});
				box.appendChild(button);
			}
		});
		document.body.appendChild(box);
		toastTimer = setTimeout(function () {
			box.remove();
		}, isError ? 12000 : 8000);
	}

	// A message to show after the page reloads (the vendor changes everything on the screen)
	var pending = window.sessionStorage ? sessionStorage.getItem('einvoicingFlowToast') : null;
	if (pending) {
		sessionStorage.removeItem('einvoicingFlowToast');
		toast(pending, false);
	}

	/* ---------- Tooltips of the content replaced by a call ---------- */

	function initTooltips(container) {
		// Dolibarr 24 and later initialise the content they are told about, tooltips included
		if (window.Dolibarr && typeof window.Dolibarr.initNewContent === 'function') {
			window.Dolibarr.initNewContent(container);
			return;
		}
		// Before, as the footer of the core does on the load of the page
		if (window.jQuery && jQuery.fn.tooltip) {
			jQuery(container).find('.classfortooltip').tooltip({
				show: {collision: 'flipfit', effect: 'toggle', delay: 50, duration: 20},
				hide: {delay: 250, duration: 20},
				tooltipClass: 'mytooltip',
				content: function () {
					return jQuery(this).prop('title');
				}
			});
		}
	}

	/* ---------- What the import would stop on ---------- */

	function showBlockers(blockers, shown) {
		var button = document.getElementById('flowimport');
		var info = document.getElementById('flowblockers');
		if (!button || !Array.isArray(blockers)) {
			return;
		}
		var blocked = blockers.length > 0;
		button.disabled = blocked;
		button.classList.toggle('butActionRefused', blocked);
		button.title = blocked ? cfg.msgBlocked + ' ' + blockers.join(' ') : '';
		if (info) {
			shown = Array.isArray(shown) ? shown : blockers;
			info.textContent = shown.join(' ');
			info.classList.toggle('hidden', shown.length === 0);
		}
	}

	/* ---------- Search list of a product or a thirdparty ---------- */

	function picker(root, onPick) {
		var input = root.querySelector('.flowpickerinput');
		var hidden = root.querySelector('input[type=hidden]');
		var list = root.querySelector('.flowpickerlist');
		var items = [];
		var active = -1;
		var timer = null;
		var asked = 0;

		function close() {
			list.hidden = true;
			input.setAttribute('aria-expanded', 'false');
			active = -1;
		}
		function highlight(index) {
			active = index;
			Array.prototype.forEach.call(list.children, function (li, i) {
				li.setAttribute('aria-selected', i === index ? 'true' : 'false');
				if (i === index) {
					li.scrollIntoView({block: 'nearest'});
				}
			});
		}
		function choose(index) {
			var item = items[index];
			if (!item || item.blocked) {
				return;
			}
			hidden.value = item.id;
			input.value = item.ref;
			input.removeAttribute('aria-invalid');
			close();
			if (onPick) {
				onPick(item);
			}
		}
		function render() {
			list.innerHTML = '';
			if (!items.length) {
				var empty = document.createElement('li');
				empty.className = 'flowpickerempty opacitymedium';
				empty.textContent = cfg.msgNoresult;
				list.appendChild(empty);
			}
			items.forEach(function (item, index) {
				var li = document.createElement('li');
				li.setAttribute('role', 'option');
				var strong = document.createElement('b');
				strong.textContent = item.ref;
				li.appendChild(strong);
				if (item.label) {
					li.appendChild(document.createTextNode(' - ' + item.label));
				}
				if (item.blocked) {
					li.setAttribute('aria-disabled', 'true');
					li.appendChild(document.createTextNode(' (' + item.blocked + ')'));
				}
				li.addEventListener('mousedown', function (e) {
					e.preventDefault();
					choose(index);
				});
				list.appendChild(li);
			});
			list.hidden = false;
			input.setAttribute('aria-expanded', 'true');
			active = -1;
		}
		input.addEventListener('input', function () {
			hidden.value = '';
			clearTimeout(timer);
			var query = input.value.trim();
			if (query.length < 2) {
				close();
				return;
			}
			timer = setTimeout(function () {
				var ask = ++asked;
				var searches = {thirdparty: 'searchthirdparty', buyref: 'searchbuyref'};
				var data = {q: query};
				if (root.dataset.line) {
					data.line = root.dataset.line;	// The buying prices are searched for the reference of a line
				}
				post(searches[root.dataset.kind] || 'searchproduct', data).then(function (answer) {
					if (ask !== asked) {
						return;	// An older answer arriving after a newer one
					}
					items = answer.results || [];
					render();
				});
			}, 250);
		});
		input.addEventListener('keydown', function (e) {
			if (e.key === 'ArrowDown' && items.length) {
				e.preventDefault();
				highlight(Math.min(active + 1, items.length - 1));
			} else if (e.key === 'ArrowUp' && items.length) {
				e.preventDefault();
				highlight(Math.max(active - 1, 0));
			} else if (e.key === 'Enter') {
				e.preventDefault();
				if (active >= 0) {
					choose(active);
				}
			} else if (e.key === 'Escape' && !list.hidden) {
				e.stopPropagation();
				e.preventDefault();
				close();
			}
		});
		input.addEventListener('blur', function () {
			setTimeout(close, 150);
		});

		return {
			reset: function () {
				input.value = '';
				hidden.value = '';
				close();
			},
			focus: function () {
				input.focus();
			},
			value: function () {
				return hidden.value;
			},
			invalid: function () {
				input.setAttribute('aria-invalid', 'true');
				input.focus();
			}
		};
	}

	/* ---------- The product of a line, changed in its cell ---------- */

	var table = document.getElementById('flowlines');

	function cellOf(key) {
		return table ? table.querySelector('.flowproductcell[data-line="' + key + '"]') : null;
	}

	function refCellOf(key) {
		return table ? table.querySelector('.flowrefcell[data-line="' + key + '"]') : null;
	}

	function saveLine(key, action, data, withUndo) {
		var cell = cellOf(key);
		cell.classList.add('flowsaving');
		return post(action, Object.assign({line: key}, data || {})).then(function (answer) {
			cell.classList.remove('flowsaving');
			if (answer.error) {
				toast(answer.error, true, null, function () {
					saveLine(key, action, data, withUndo);
				});
				return;
			}
			cell.innerHTML = answer.cell;
			initTooltips(cell);
			var refcell = refCellOf(key);
			if (refcell && typeof answer.refcell === 'string') {
				refcell.innerHTML = answer.refcell;
				initTooltips(refcell);
			}
			showBlockers(answer.blockers, answer.blockersshown);
			var missing = document.getElementById('flowmissing');
			if (missing && typeof answer.missing === 'number') {
				missing.textContent = answer.missinglabel;
				missing.classList.toggle('hidden', answer.missing === 0);
			}
			var undo = null;
			if (answer.undo) {
				// Remembering and forgetting undo each other
				undo = function () {
					saveLine(key, answer.undo, {}, false);
				};
			} else if (withUndo) {
				undo = function () {
					if (answer.previous > 0) {
						saveLine(key, 'setproduct', {productid: answer.previous}, false);
					} else {
						saveLine(key, 'unsetproduct', {}, false);
					}
				};
			}
			toast(answer.message, false, undo);
		});
	}

	// The cell becomes a search list: of products by default, of the buying prices of the vendor to
	// link the reference of the line to one of them (kind 'buyref')
	function editCell(key, kind) {
		// The reference of the vendor is picked beside the reference invoiced
		var cell = (kind === 'buyref') ? refCellOf(key) : cellOf(key);
		// The tooltip of the button replaced would stay on screen
		Array.prototype.forEach.call(document.querySelectorAll('.ui-tooltip'), function (tip) {
			tip.remove();
		});
		var before = cell.innerHTML;
		var tpl = document.createElement('div');
		tpl.className = 'flowpicker';
		tpl.dataset.kind = kind || 'product';
		tpl.dataset.line = key;
		tpl.innerHTML = '<input type="text" class="flat ' + (kind === 'buyref' ? 'minwidth150' : 'minwidth300') + ' flowpickerinput" autocomplete="off" role="combobox" aria-expanded="false">'
			+ '<input type="hidden" value=""><ul class="flowpickerlist" role="listbox" hidden></ul>';
		var input = tpl.querySelector('.flowpickerinput');
		var placeholder = (kind === 'buyref') ? cfg.msgSearchBuyref : cfg.msgSearch;
		input.placeholder = placeholder;
		input.setAttribute('aria-label', placeholder);
		cell.innerHTML = '';
		cell.appendChild(tpl);
		var restored = false;
		function restore() {
			if (!restored) {
				restored = true;
				cell.innerHTML = before;
			}
		}
		var pick = picker(tpl, function (item) {
			restored = true;
			cell.innerHTML = before;
			if (kind === 'buyref') {
				saveLine(key, 'setalias', {rowid: item.id}, false);
			} else {
				saveLine(key, 'setproduct', {productid: item.id}, true);
			}
		});
		input.addEventListener('keydown', function (e) {
			if (e.key === 'Escape') {
				restore();
			}
		});
		input.addEventListener('blur', function () {
			setTimeout(function () {
				if (!tpl.querySelector('.flowpickerlist:not([hidden])')) {
					restore();
				}
			}, 200);
		});
		pick.focus();
	}

	if (table) {
		table.addEventListener('click', function (e) {
			var button = e.target.closest('.flowcellbtn, .btn-low-emphasis');
			if (!button || !button.dataset.line) {
				return;
			}
			var key = button.dataset.line;
			if (button.classList.contains('flowproductedit')) {
				editCell(key);
			} else if (button.classList.contains('flowproductunset')) {
				saveLine(key, 'unsetproduct', {}, true);
			} else if (button.classList.contains('flowproductremember')) {
				saveLine(key, 'remember', {}, false);
			} else if (button.classList.contains('flowproductforget')) {
				saveLine(key, 'forget', {}, false);
			} else if (button.classList.contains('flowproductcreate')) {
				selectOnly(key);
				openCreate();
			} else if (button.classList.contains('flowbuylink')) {
				editCell(key, 'buyref');
			} else if (button.classList.contains('flowbuyunlink')) {
				saveLine(key, 'unsetalias', {}, false);
			}
		});
		// What the import writes in the buying prices of the vendor, decided for this invoice
		table.addEventListener('change', function (e) {
			var toggle = e.target.closest('.flowbuytoggle');
			if (toggle) {
				saveLine(toggle.dataset.line, 'setlinebuy', {what: toggle.dataset.what, value: toggle.checked ? 1 : 0}, false);
			}
		});
	}

	/* ---------- Lines picked, and their actions ---------- */

	var form = document.getElementById('flowlinesform');
	var boxes = Array.prototype.slice.call(document.querySelectorAll('#flowlines .flowlinecheck'));
	var all = document.getElementById('flowlinesall');
	var bar = document.getElementById('flowmassbar');
	var massAction = document.getElementById('flowmassaction');
	var massConfirm = document.getElementById('flowmassconfirm');
	var last = null;

	function picked() {
		return boxes.filter(function (box) {
			return box.checked;
		});
	}
	function refresh() {
		boxes.forEach(function (box) {
			box.closest('tr').classList.toggle('flowlinepicked', box.checked);
		});
		var nb = picked().length;
		if (bar) {
			bar.classList.toggle('flowmassidle', nb === 0);
			bar.querySelector('#flowlinesnb b').textContent = nb;
		}
		if (all) {
			all.checked = nb > 0 && nb === boxes.length;
		}
	}
	function selectOnly(key) {
		boxes.forEach(function (box) {
			box.checked = (box.value === key);
		});
		refresh();
	}

	if (all) {
		all.addEventListener('change', function () {
			boxes.forEach(function (box) {
				box.checked = all.checked;
			});
			refresh();
		});
	}
	boxes.forEach(function (box, index) {
		box.addEventListener('click', function (e) {
			if (e.shiftKey && last !== null) {
				var from = Math.min(last, index);
				var to = Math.max(last, index);
				for (var i = from; i <= to; i++) {
					boxes[i].checked = box.checked;
				}
			}
			last = index;
			refresh();
		});
		// Shift+click selects a range of lines, Ctrl+click adds one: not text, nor cells (Firefox)
		box.closest('tr').addEventListener('mousedown', function (e) {
			if ((e.shiftKey || e.ctrlKey || e.metaKey) && !e.target.closest('a, input[type=text], select, textarea, .flowpicker')) {
				e.preventDefault();
			}
		});
		box.closest('tr').addEventListener('click', function (e) {
			if ((e.shiftKey || e.ctrlKey || e.metaKey) && window.getSelection) {
				window.getSelection().removeAllRanges();	// Left by a browser that selects all the same
			}
			if (e.target.closest('a, input, button, select, label, .flowpicker')) {
				return;
			}
			// A plain click on a line leaves the selection alone: only its checkbox, Ctrl+click and
			// Shift+click change it
			if (e.shiftKey && last !== null) {
				var from = Math.min(last, index);
				var to = Math.max(last, index);
				for (var i = from; i <= to; i++) {
					boxes[i].checked = true;
				}
			} else if (e.ctrlKey || e.metaKey) {
				box.checked = !box.checked;
			} else {
				return;
			}
			last = index;
			refresh();
		});
	});

	if (massAction) {
		var onMassActionChange = function () {
			massConfirm.disabled = !massAction.value;
		};
		massAction.addEventListener('change', onMassActionChange);
		// The core turns the select into a select2 combo, which only fires a jQuery change event
		if (window.jQuery) {
			window.jQuery(massAction).on('change', onMassActionChange);
		}
		massConfirm.addEventListener('click', function () {
			if (massAction.value === 'massassign') {
				openAssign();
			} else if (massAction.value === 'masscreate') {
				openCreate();
			} else if (['massunset', 'massbuyall', 'massbuynone'].indexOf(massAction.value) >= 0) {
				submitLines(massAction.value);
			}
		});
	}

	function submitLines(action) {
		document.getElementById('flowlinesaction').value = action;
		form.submit();
	}

	/* ---------- Dialogs ---------- */

	Array.prototype.forEach.call(document.querySelectorAll('.flowdialog .flowdialogcancel'), function (button) {
		button.addEventListener('click', function () {
			button.closest('dialog').close();
		});
	});

	var assignDialog = document.getElementById('flowassigndialog');
	var assignPicker = assignDialog ? picker(assignDialog.querySelector('.flowpicker')) : null;
	function openAssign() {
		assignPicker.reset();
		assignDialog.querySelector('.flowdialogcount').textContent = bar.querySelector('#flowlinesnb').textContent;
		assignDialog.showModal();
		assignPicker.focus();
	}
	if (assignDialog) {
		assignDialog.querySelector('.flowdialogsubmit').addEventListener('click', function () {
			if (!assignPicker.value()) {
				assignPicker.invalid();
				return;
			}
			submitLines('massassign');
		});
	}

	var createDialog = document.getElementById('flowcreatedialog');
	function openCreate() {
		if (!createDialog) {
			return;
		}
		var keys = picked().map(function (box) {
			return box.value;
		});
		Array.prototype.forEach.call(createDialog.querySelectorAll('.flowcreaterow'), function (row) {
			var shown = keys.indexOf(row.dataset.line) >= 0;
			row.classList.toggle('hidden', !shown);
			Array.prototype.forEach.call(row.querySelectorAll('input, select'), function (field) {
				field.disabled = !shown;
			});
		});
		createDialog.showModal();
		var first = createDialog.querySelector('.flowcreaterow:not(.hidden) input');
		if (first) {
			first.focus();
		}
	}
	if (createDialog) {
		createDialog.querySelector('.flowdialogsubmit').addEventListener('click', function () {
			submitLines('masscreate');
		});
		createDialog.addEventListener('close', function () {
			Array.prototype.forEach.call(createDialog.querySelectorAll('.flowcreaterow input, .flowcreaterow select'), function (field) {
				field.disabled = true;
			});
		});
	}

	/* ---------- The vendor ---------- */

	var vendorDialog = document.getElementById('flowvendordialog');
	var vendorEdit = document.getElementById('flowvendoredit');
	if (vendorDialog && vendorEdit) {
		var vendorPicker = picker(vendorDialog.querySelector('.flowpicker'), function () {
			Array.prototype.forEach.call(vendorDialog.querySelectorAll('input[name=flowvendorpick]'), function (radio) {
				radio.checked = false;
			});
		});
		vendorEdit.addEventListener('click', function () {
			vendorPicker.reset();
			vendorDialog.showModal();
		});
		Array.prototype.forEach.call(vendorDialog.querySelectorAll('input[name=flowvendorpick]'), function (radio) {
			radio.addEventListener('change', function () {
				vendorPicker.reset();
			});
		});
		document.getElementById('flowvendorsubmit').addEventListener('click', function () {
			var radio = vendorDialog.querySelector('input[name=flowvendorpick]:checked');
			var socid = radio ? radio.value : vendorPicker.value();
			if (!socid) {
				vendorPicker.invalid();
				return;
			}
			var button = this;
			button.disabled = true;
			post('setvendor', {socid: socid}).then(function (answer) {
				button.disabled = false;
				if (answer.error) {
					toast(answer.error, true);
					return;
				}
				if (window.sessionStorage) {
					sessionStorage.setItem('einvoicingFlowToast', answer.message);
				}
				window.location.reload();
			});
		});
	}

	/* ---------- What the import writes in the buying prices of the vendor ---------- */

	var rulesDialog = document.getElementById('flowrulesdialog');
	var rulesEdit = document.getElementById('flowrulesedit');
	if (rulesDialog && rulesEdit) {
		rulesEdit.addEventListener('click', function () {
			rulesDialog.showModal();
		});
		document.getElementById('flowrulessubmit').addEventListener('click', function () {
			var button = this;
			button.disabled = true;
			post('setvendorrule', {
				learn: rulesDialog.querySelector('select[name=learn]').value,
				price: rulesDialog.querySelector('select[name=price]').value
			}).then(function (answer) {
				button.disabled = false;
				if (answer.error) {
					toast(answer.error, true);
					return;
				}
				if (window.sessionStorage) {
					sessionStorage.setItem('einvoicingFlowToast', answer.message);
				}
				window.location.reload();
			});
		});
	}

	refresh();
});
