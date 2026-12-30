(function () {
	'use strict';

	const search = document.getElementById('hfc-search');
	const results = document.getElementById('hfc-results');
	const status = document.getElementById('hfc-search-status');
	const items = document.getElementById('hfc-items');
	const empty = document.getElementById('hfc-empty');
	const form = document.getElementById('hfc-fast-order-form');
	let timer;
	let sequence = 0;
	let previewTimer;
	let previewSequence = 0;
	let shippingChoiceTouched = false;
	let syncingShortcutQuery = false;
	const shortcutSelections = new Map();
	const draftVersion = 3;
	const draftMaxAge = 12 * 60 * 60 * 1000;
	let draftTimer;
	let draftDisabled = false;

	function post(action, body, nonce) {
		body.set('action', action);
		body.set('nonce', nonce || hfcFastOrder.nonce);
		if (nonce) body.set('_wpnonce', nonce);
		return fetch(hfcFastOrder.ajaxUrl, { method: 'POST', body: body, credentials: 'same-origin' })
			.then(function (response) {
				if (!response.ok) throw new Error('Request failed');
				return response.json();
			});
	}

	function get(action, term, mode) {
		const params = new URLSearchParams({ action: action, nonce: hfcFastOrder.nonce, term: term });
		if (mode) params.set('mode', mode);
		return fetch(hfcFastOrder.ajaxUrl + '?' + params.toString(), { credentials: 'same-origin' })
			.then(function (response) {
				if (!response.ok) throw new Error('Request failed');
				return response.json();
			});
	}

	function setText(id, text) {
		document.getElementById(id).textContent = text;
	}

	function lineDiscountControl(inputName, typeName, label) {
		const control = document.createElement('div');
		control.className = 'hfc-line-discount';
		['fixed', 'percent'].forEach(function (type) {
			const option = document.createElement('label');
			const radio = document.createElement('input');
			radio.type = 'radio';
			radio.name = typeName;
			radio.value = type;
			radio.checked = type === 'percent';
			const text = document.createElement('span');
			text.textContent = type === 'fixed' ? '£' : '%';
			option.append(radio, text);
			control.appendChild(option);
		});
		const discount = document.createElement('input');
		discount.type = 'number';
		discount.className = 'hfc-discount-input';
		discount.name = inputName;
		discount.min = '0';
		discount.max = '100';
		discount.step = '0.01';
		discount.value = '0';
		discount.setAttribute('aria-label', 'Discount for ' + label);
		control.appendChild(discount);
		control.addEventListener('change', function () {
			const type = control.querySelector('input[type="radio"]:checked').value;
			discount.max = type === 'percent' ? '100' : '';
		});
		return control;
	}

	function addProduct(product) {
		const existing = document.getElementById('hfc-item-' + product.id);
		if (existing) {
			const quantity = existing.querySelector('input[name^="items["]');
			quantity.value = Math.min(10000, Number(quantity.value || 0) + 1);
			schedulePreview(0);
			return;
		}
		const row = document.createElement('tr');
		row.id = 'hfc-item-' + product.id;
		row.dataset.hfcProduct = JSON.stringify(product);
		const name = document.createElement('td');
		name.className = 'hfc-item-name';
		const wrap = document.createElement('div');
		wrap.style.display = 'flex';
		wrap.style.gap = '12px';
		const image = document.createElement('img');
		image.src = product.image;
		image.alt = '';
		image.width = 48;
		image.height = 48;
		image.style.objectFit = 'contain';
		const info = document.createElement('div');
		const title = document.createElement(product.edit ? 'a' : 'strong');
		title.textContent = product.full || product.name;
		if (product.edit) {
			title.href = product.edit;
			title.target = '_blank';
			title.rel = 'noopener';
		}
		info.appendChild(title);
		const detail = function (label, value) {
			const line = document.createElement('div');
			line.style.color = '#646970';
			const strong = document.createElement('strong');
			strong.textContent = label + ': ';
			line.append(strong, value);
			info.appendChild(line);
		};
		if (product.sku) detail('SKU', product.sku);
		if (product.variation_id) detail('Variation ID', String(product.variation_id));
		(product.attrs || []).forEach(function (attr) { detail(attr.label, attr.value); });
		wrap.append(image, info);
		name.appendChild(wrap);
		const discountCell = document.createElement('td');
		discountCell.appendChild(lineDiscountControl(
			'item_discounts[' + product.id + ']',
			'item_discount_types[' + product.id + ']',
			product.full || product.name
		));
		const price = document.createElement('td');
		price.className = 'hfc-price';
		const priceInput = document.createElement('input');
		priceInput.type = 'number';
		priceInput.className = 'hfc-price-input';
		priceInput.name = 'item_prices[' + product.id + ']';
		priceInput.min = '0';
		priceInput.step = hfcFastOrder.priceDecimals > 0 ? String(1 / Math.pow(10, hfcFastOrder.priceDecimals)) : '1';
		priceInput.value = productPrice(product);
		priceInput.required = true;
		priceInput.setAttribute('aria-label', 'Unit price for ' + (product.full || product.name));
		price.appendChild(priceInput);
		const qtyCell = document.createElement('td');
		const quantity = document.createElement('input');
		quantity.type = 'number';
		quantity.name = 'items[' + product.id + ']';
		quantity.min = '1';
		quantity.max = '10000';
		quantity.step = '1';
		quantity.value = '1';
		quantity.required = true;
		quantity.setAttribute('aria-label', 'Quantity for ' + (product.full || product.name));
		qtyCell.append('× ', quantity);
		const vat = document.createElement('td');
		vat.className = 'hfc-line-tax';
		vat.textContent = '—';
		const gross = document.createElement('td');
		gross.className = 'hfc-line-gross';
		gross.textContent = '—';
		const discountAmount = document.createElement('td');
		discountAmount.className = 'hfc-line-discount-amount';
		discountAmount.textContent = '—';
		const net = document.createElement('td');
		net.className = 'hfc-line-net';
		net.textContent = '—';
		const subtotal = document.createElement('td');
		subtotal.className = 'hfc-line-subtotal';
		subtotal.textContent = '—';
		const removeCell = document.createElement('td');
		const remove = document.createElement('button');
		remove.type = 'button';
		remove.className = 'button hfc-remove-line';
		remove.textContent = '×';
		remove.setAttribute('aria-label', 'Remove ' + (product.full || product.name));
		remove.addEventListener('click', function () {
			row.remove();
			empty.hidden = items.querySelectorAll('input').length > 0;
			schedulePreview(0);
		});
		removeCell.appendChild(remove);
		row.append(name, discountCell, price, qtyCell, subtotal, discountAmount, net, vat, gross, removeCell);
		items.appendChild(row);
		empty.hidden = true;
		schedulePreview(0);
	}

	function draftControlValues() {
		const values = [];
		form.querySelectorAll('input[name], select[name], textarea[name]').forEach(function (control) {
			const name = control.name;
			if (!name || name === 'action' || name === '_wpnonce' || name === '_wp_http_referer' ||
				name.indexOf('items[') === 0 || name.indexOf('item_prices[') === 0 || name.indexOf('item_discounts[') === 0 ||
				name.indexOf('item_discount_types[') === 0 || name.indexOf('custom[') === 0) {
				return;
			}
			values.push({
				name: name,
				value: control.value,
				checked: control.type === 'checkbox' || control.type === 'radio' ? control.checked : null
			});
		});
		return values;
	}

	function draftProducts() {
		return Array.from(items.querySelectorAll('tr[data-hfc-product]')).map(function (row) {
			const product = JSON.parse(row.dataset.hfcProduct);
			const quantity = row.querySelector('input[name^="items["]');
			const price = row.querySelector('input[name^="item_prices["]');
			const discount = row.querySelector('.hfc-discount-input');
			const discountType = row.querySelector('input[name^="item_discount_types["]:checked');
			return {
				product: product,
				quantity: quantity ? quantity.value : '1',
				price: price ? price.value : productPrice(product),
				discount: discount ? discount.value : '0',
				discountType: discountType ? discountType.value : 'percent'
			};
		});
	}

	function productPrice(product) {
		return Number.isFinite(Number(product.unit_price)) ? Number(product.unit_price).toFixed(hfcFastOrder.priceDecimals) : '';
	}

	function draftCustomLines() {
		return Array.from(items.querySelectorAll('tr[id^="hfc-custom-"]')).map(function (row) {
			const line = {};
			row.querySelectorAll('input[name^="custom["]').forEach(function (control) {
				if ((control.type === 'radio' || control.type === 'checkbox') && !control.checked) return;
				const match = control.name.match(/\[([a-z_]+)\]$/);
				if (match) line[match[1]] = control.value;
			});
			return line;
		});
	}

	function saveDraft() {
		if (draftDisabled) return;
		const status = document.getElementById('hfc-draft-status');
		try {
			const draft = {
				version: draftVersion,
				loadedOrderNumber: loadedOrderNumber,
				controls: draftControlValues(),
				products: draftProducts(),
				custom: draftCustomLines(),
				updated: Date.now()
			};
			sessionStorage.setItem(hfcFastOrder.draftKey, JSON.stringify(draft));
			status.textContent = draft.products.length || draft.custom.length || draft.controls.some(function (control) {
				return control.value && control.name !== 'shipping_choice_fallback' && control.name !== 'shipping_choice_touched';
			}) ? 'Order draft saved in this browser.' : '';
		} catch (error) {
			status.textContent = 'Order draft could not be saved in this browser.';
		}
	}

	function scheduleDraftSave() {
		clearTimeout(draftTimer);
		draftTimer = setTimeout(saveDraft, 300);
	}

	function clearDraft(permanent) {
		clearTimeout(draftTimer);
		if (permanent) draftDisabled = true;
		try {
			sessionStorage.removeItem(hfcFastOrder.draftKey);
		} catch (error) {
			document.getElementById('hfc-draft-status').textContent = 'The saved browser draft could not be cleared.';
		}
	}

	function loadProducts(mode) {
		mode = mode === 'full' ? 'full' : 'fast';
		const current = ++sequence;
		status.textContent = mode === 'full' ? 'Running full WooCommerce search…' : 'Loading products…';
		get('hfc_fast_order_products', search.value.trim(), mode)
			.then(function (response) {
				if (current !== sequence) return;
				if (!response.success || !Array.isArray(response.data)) throw new Error('Search failed');
				results.replaceChildren();
				if (mode === 'full') {
					status.textContent = response.data.length
						? 'Full WooCommerce search: ' + response.data.length + (response.data.length === 1 ? ' product found.' : ' products found.')
						: 'Full WooCommerce search: 0 products found.';
				} else {
					status.textContent = response.data.length
						? (search.value.trim() ? 'Search results:' : 'Popular products from previous fast orders:')
						: 'No products found.';
				}
				response.data.forEach(function (product) {
					const button = document.createElement('button');
					button.type = 'button';
					button.className = 'button';
					button.setAttribute('role', 'option');
					button.setAttribute('aria-selected', 'false');
					const summary = document.createElement('span');
					summary.className = 'hfc-product-result-summary';
					summary.textContent = product.name + ' — ' + product.price;
					const fullName = document.createElement('span');
					fullName.className = 'hfc-product-result-name';
					fullName.textContent = product.full || product.name;
					button.append(summary, fullName);
					button.addEventListener('click', function () { addProduct(product); });
					button.addEventListener('focus', function () {
						results.querySelectorAll('button').forEach(function (option) {
							option.setAttribute('aria-selected', option === button ? 'true' : 'false');
						});
					});
					button.addEventListener('keydown', function (event) {
						const buttons = Array.from(results.querySelectorAll('button'));
						const current = buttons.indexOf(button);
						let next;
						if (event.key === 'ArrowDown') next = Math.min(buttons.length - 1, current + 1);
						else if (event.key === 'ArrowUp') next = current - 1;
						else if (event.key === 'Home') next = 0;
						else if (event.key === 'End') next = buttons.length - 1;
						else if (event.key === 'Enter') {
							event.preventDefault();
							button.click();
							return;
						} else if (event.key === 'Escape') {
							event.preventDefault();
							search.focus();
							return;
						} else return;
						event.preventDefault();
						if (next < 0) {
							search.focus();
						} else {
							buttons[next].focus();
							buttons[next].scrollIntoView({ block: 'nearest' });
						}
					});
					results.appendChild(button);
				});
			})
			.catch(function () {
				if (current !== sequence) return;
				results.replaceChildren();
				status.textContent = 'Unable to load products. Please try again.';
			});
	}

	function renderPreview(data) {
		const ids = {
			'hfc-subtotal': 'subtotal', 'hfc-fees': 'fees', 'hfc-coupon': 'coupon', 'hfc-coupon-tax': 'couponTax', 'hfc-coupon-inc': 'couponInc',
			'hfc-discount': 'discount', 'hfc-discount-tax': 'discountTax', 'hfc-discount-inc': 'discountInc',
			'hfc-discount-all': 'discountAll', 'hfc-shipping': 'shipping', 'hfc-shipping-tax': 'shippingTax',
			'hfc-shipping-inc': 'shippingInc', 'hfc-shipping-sum': 'shipping', 'hfc-tax-total': 'taxTotal',
			'hfc-grand': 'total'
		};
		const dashed = ['hfc-subtotal', 'hfc-shipping-sum', 'hfc-tax-total', 'hfc-grand'];
		if (data.empty) {
			Object.keys(ids).forEach(function (id) { setText(id, dashed.indexOf(id) !== -1 ? '—' : ''); });
			setText('hfc-coupon-notices', '');
			setText('hfc-ship-info', '');
			return;
		}
		Object.keys(ids).forEach(function (id) { setText(id, String(data[ids[id]])); });
		Object.keys(data.custom || {}).forEach(function (index) {
			const row = document.getElementById('hfc-custom-' + index);
			if (!row) return;
			row.querySelector('.hfc-line-subtotal').textContent = data.custom[index].subtotal;
			row.querySelector('.hfc-line-discount-amount').textContent = data.custom[index].discount;
			row.querySelector('.hfc-line-net').textContent = data.custom[index].total;
			row.querySelector('.hfc-line-tax').textContent = data.custom[index].tax;
			row.querySelector('.hfc-line-gross').textContent = data.custom[index].gross;
		});
		data.lines.forEach(function (line) {
			const row = document.getElementById('hfc-item-' + line.id);
			if (!row) return;
			row.querySelector('.hfc-line-subtotal').textContent = line.subtotal;
			row.querySelector('.hfc-line-discount-amount').textContent = line.discount;
			row.querySelector('.hfc-line-net').textContent = line.total;
			row.querySelector('.hfc-line-tax').textContent = line.tax;
			row.querySelector('.hfc-line-gross').textContent = line.gross;
		});
		setText('hfc-coupon-notices', data.notices.join(' '));
		const info = [];
		info.push('Shipping zone: ' + (data.zone || 'none matched'));
		if (data.classes.length) info.push('Shipping class: ' + data.classes.join(', '));
		setText('hfc-ship-info', info.join(' · '));
		const list = document.getElementById('hfc-rate-list');
		const selected = form.querySelector('input[name="shipping_choice"]:checked');
		const fallback = document.getElementById('hfc-shipping-choice-fallback');
		const selectedValue = shippingChoiceTouched ? (selected ? selected.value : fallback.value) : (data.shippingChoice || '');
		list.replaceChildren();
		let found = selectedValue === 'none' || selectedValue === 'manual';
		data.rates.forEach(function (rate, index) {
			const label = document.createElement('label');
			const radio = document.createElement('input');
			radio.type = 'radio';
			radio.name = 'shipping_choice';
			radio.value = rate.id;
			if (rate.id === selectedValue || ( '' === selectedValue && 0 === index )) {
				radio.checked = true;
				found = true;
			}
			label.append(radio, ' ' + rate.label);
			list.appendChild(label);
		});
		if (!found) {
			const firstRate = list.querySelector('input[name="shipping_choice"]');
			const freeChoice = form.querySelector('input[name="shipping_choice"][value="none"]');
			(firstRate || freeChoice).checked = true;
		}
		selectFallbackShippingChoice();
	}

	function selectFallbackShippingChoice() {
		const checked = form.querySelector('input[name="shipping_choice"]:checked');
		const fallback = document.getElementById('hfc-shipping-choice-fallback');
		if (checked) fallback.value = checked.value;
		document.getElementById('hfc-shipping-choice-touched').value = shippingChoiceTouched ? '1' : '0';
	}

	function preview() {
		const current = ++previewSequence;
		if (!items.querySelector('input')) {
			renderPreview({ empty: true });
			return;
		}
		setText('hfc-grand', 'Calculating…');
		post('hfc_fast_order_preview', new FormData(form))
			.then(function (response) {
				if (current !== previewSequence) return;
				if (!response.success) {
					setText('hfc-grand', '—');
					setText('hfc-coupon-notices', typeof response.data === 'string' ? response.data : 'Unable to calculate totals.');
					return;
				}
				renderPreview(response.data);
			})
			.catch(function () {
				if (current === previewSequence) setText('hfc-grand', 'Unable to calculate totals.');
			});
	}

	function schedulePreview(delay) {
		clearTimeout(previewTimer);
		previewSequence++;
		previewTimer = setTimeout(preview, typeof delay === 'number' ? delay : 250);
		scheduleDraftSave();
	}

	function customLineIcon(type) {
		const icon = document.createElement('span');
		icon.className = 'hfc-custom-line-icon';
		icon.setAttribute('aria-hidden', 'true');
		const svgNamespace = 'http://www.w3.org/2000/svg';
		const svg = document.createElementNS(svgNamespace, 'svg');
		svg.setAttribute('viewBox', '0 0 32 32');
		const addPath = function (d) {
			const path = document.createElementNS(svgNamespace, 'path');
			path.setAttribute('d', d);
			svg.appendChild(path);
		};
		if (type === 'fee') {
			addPath('M8 4h13a3 3 0 0 1 3 3v21l-4-2-4 2-4-2-4 2V4z');
			addPath('M12 10h8M12 14h8M12 18h5');
		} else {
			icon.classList.add('is-special');
			svg.setAttribute('viewBox', '0 0 64 64');
			const badgePoints = [];
			for (let point = 0; point < 32; point++) {
				const angle = -Math.PI / 2 + point * Math.PI / 16;
				const radius = point % 2 === 0 ? 31 : 27;
				badgePoints.push((32 + Math.cos(angle) * radius).toFixed(2) + ',' + (32 + Math.sin(angle) * radius).toFixed(2));
			}
			const addElement = function (name, attributes, text) {
				const element = document.createElementNS(svgNamespace, name);
				Object.keys(attributes).forEach(function (key) { element.setAttribute(key, attributes[key]); });
				if (text) element.textContent = text;
				svg.appendChild(element);
				return element;
			};
			addElement('polygon', { points: badgePoints.join(' '), fill: '#b21d2a' });
			addElement('circle', { cx: '32', cy: '32', r: '23', fill: '#fff', stroke: '#b21d2a', 'stroke-width': '3' });
			addElement('circle', { cx: '32', cy: '32', r: '19', fill: 'none', stroke: '#b21d2a', 'stroke-width': '1.5' });
			[[32, 14], [22, 20], [42, 20], [23, 46], [41, 46]].forEach(function (star) {
				const points = [];
				for (let point = 0; point < 10; point++) {
					const angle = -Math.PI / 2 + point * Math.PI / 5;
					const radius = point % 2 === 0 ? 4.2 : 1.8;
					points.push((star[0] + Math.cos(angle) * radius).toFixed(2) + ',' + (star[1] + Math.sin(angle) * radius).toFixed(2));
				}
				addElement('polygon', { points: points.join(' '), fill: '#b21d2a' });
			});
			addElement('rect', { x: '2', y: '23', width: '60', height: '20', rx: '3', fill: '#b21d2a', stroke: '#fff', 'stroke-width': '2' });
			addElement('text', { x: '32', y: '32', 'text-anchor': 'middle', fill: '#fff', 'font-family': 'Arial,sans-serif', 'font-size': '8', 'font-weight': '700' }, 'SPECIAL');
			addElement('text', { x: '32', y: '40', 'text-anchor': 'middle', fill: '#fff', 'font-family': 'Arial,sans-serif', 'font-size': '8', 'font-weight': '700' }, 'ORDER');
		}
		icon.appendChild(svg);
		return icon;
	}

	search.addEventListener('input', function () {
		if (!syncingShortcutQuery) syncSearchShortcutSelections();
		document.getElementById('hfc-full-search').disabled = !search.value.trim();
		clearTimeout(timer);
		sequence++;
		timer = setTimeout(loadProducts, 250);
	});

	document.getElementById('hfc-search-clear').addEventListener('click', function () {
		clearTimeout(timer);
		search.value = '';
		document.getElementById('hfc-full-search').disabled = true;
		syncSearchShortcutSelections();
		sequence++;
		loadProducts();
		search.focus();
	});

	document.getElementById('hfc-full-search').addEventListener('click', function () {
		const term = search.value.trim();
		if (!term) {
			search.focus();
			return;
		}
		clearTimeout(timer);
		sequence++;
		loadProducts('full');
	});

	function escapeRegExp(value) {
		return value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
	}

	function queryHasTerm(query, term) {
		return new RegExp('(?:^|\\s)' + escapeRegExp(term) + '(?=\\s|$)', 'i').test(query);
	}

	function removeAllShortcutTerms(query) {
		const buttons = Array.from(document.querySelectorAll('[data-hfc-search-term]'));
		buttons.sort(function (first, second) {
			return second.dataset.hfcSearchTerm.length - first.dataset.hfcSearchTerm.length;
		});
		return buttons.reduce(function (value, button) {
			const pattern = '(?:^|\\s)' + escapeRegExp(button.dataset.hfcSearchTerm) + '(?=\\s|$)';
			return value.replace(new RegExp(pattern, 'gi'), ' ');
		}, query).replace(/\s+/g, ' ').trim();
	}

	function syncSearchShortcutSelections() {
		const query = search.value.trim();
		shortcutSelections.clear();
		document.querySelectorAll('.hfc-search-shortcut-row').forEach(function (row) {
			const buttons = Array.from(row.querySelectorAll('[data-hfc-search-term]'));
			const active = buttons
				.filter(function (button) { return queryHasTerm(query, button.dataset.hfcSearchTerm); })
				.sort(function (first, second) {
					return second.dataset.hfcSearchTerm.length - first.dataset.hfcSearchTerm.length;
				})[0];
			if (active) shortcutSelections.set(row, active);
			buttons.forEach(function (button) {
				button.setAttribute('aria-pressed', button === active ? 'true' : 'false');
			});
		});
	}

	function updateSearchFromShortcutSelections() {
		const base = removeAllShortcutTerms(search.value.trim());
		const terms = [];
		document.querySelectorAll('.hfc-search-shortcut-row').forEach(function (row) {
			const selected = shortcutSelections.get(row);
			if (selected && !terms.some(function (term) {
				return term.toLowerCase() === selected.dataset.hfcSearchTerm.toLowerCase();
			})) {
				terms.push(selected.dataset.hfcSearchTerm);
			}
		});
		syncingShortcutQuery = true;
		search.value = terms.length ? (base ? base + ' ' : '') + terms.join(' ') : base;
		search.dispatchEvent(new Event('input', { bubbles: true }));
		syncingShortcutQuery = false;
		const query = search.value.trim();
		document.querySelectorAll('.hfc-search-shortcut-row').forEach(function (row) {
			const selected = shortcutSelections.get(row);
			row.querySelectorAll('[data-hfc-search-term]').forEach(function (button) {
				button.setAttribute('aria-pressed', button === selected && queryHasTerm(query, button.dataset.hfcSearchTerm) ? 'true' : 'false');
			});
		});
	}

	document.querySelectorAll('[data-hfc-search-term]').forEach(function (button) {
		button.addEventListener('click', function () {
			const row = button.closest('.hfc-search-shortcut-row');
			if (shortcutSelections.get(row) === button) shortcutSelections.delete(row);
			else shortcutSelections.set(row, button);
			updateSearchFromShortcutSelections();
			search.focus();
		});
	});

	document.querySelectorAll('[data-hfc-search-row-clear]').forEach(function (button) {
		button.addEventListener('click', function () {
			shortcutSelections.delete(button.closest('.hfc-search-shortcut-row'));
			updateSearchFromShortcutSelections();
			search.focus();
		});
	});

	syncSearchShortcutSelections();

	search.addEventListener('keydown', function (event) {
		if (event.key === 'ArrowDown' || event.key === 'ArrowUp') {
			const buttons = Array.from(results.querySelectorAll('button'));
			const target = event.key === 'ArrowDown' ? buttons[0] : buttons[buttons.length - 1];
			if (target) {
				event.preventDefault();
				target.focus();
				target.scrollIntoView({ block: 'nearest' });
			}
		} else if (event.key === 'Enter') {
			event.preventDefault();
		}
	});

	const ignored = ['customer_note', 'private_note', 'first_name', 'last_name', 'email', 'phone', 'address_1', 'ship_first_name', 'ship_last_name', 'ship_address_1'];
	form.addEventListener('keydown', function (event) {
		if (event.key === 'Enter' && event.target instanceof HTMLInputElement) {
			event.preventDefault();
		}
	});
	form.addEventListener('input', function (event) {
		const target = event.target;
		scheduleDraftSave();
		if (target === search || target === customerSearch || ignored.indexOf(target.name) !== -1 || !target.name) return;
		schedulePreview();
	});
	form.addEventListener('change', function (event) {
		const target = event.target;
		scheduleDraftSave();
		if (target.name === 'shipping_choice') {
			shippingChoiceTouched = true;
			document.getElementById('hfc-shipping-choice-touched').value = '1';
			selectFallbackShippingChoice();
		}
		if (target === search || target === customerSearch || ['customer_note', 'private_note', 'first_name', 'last_name', 'email', 'phone', 'ship_first_name', 'ship_last_name'].indexOf(target.name) !== -1 || !target.name) return;
		schedulePreview();
	});

	const message = document.getElementById('hfc-message');
	const emailButton = document.getElementById('hfc-email-order');
	const previewButton = document.getElementById('hfc-preview-order');
	const viewLink = document.getElementById('hfc-view-order');
	const amendOrderId = document.getElementById('hfc-amend-order-id');
	const createOrder = document.getElementById('hfc-create-order');
	const updateOrder = document.getElementById('hfc-update-order');
	let createdOrder = 0;
	let createdOrderNumber = '';
	let loadedOrderNumber = '';

	function showMessage(type, text, link) {
		message.replaceChildren();
		const box = document.createElement('div');
		box.className = 'notice notice-' + type + ' inline';
		const paragraph = document.createElement('p');
		paragraph.textContent = text;
		box.appendChild(paragraph);
		if (link) {
			const field = document.createElement('input');
			field.type = 'text';
			field.className = 'large-text';
			field.readOnly = true;
			field.value = link;
			field.addEventListener('click', function () { field.select(); });
			const wrapper = document.createElement('p');
			wrapper.appendChild(field);
			box.appendChild(wrapper);
		}
		message.appendChild(box);
		box.scrollIntoView({ block: 'nearest' });
	}

	form.addEventListener('submit', function (event) {
		event.preventDefault();
		if (createdOrder) return;
		const submit = event.submitter || createOrder;
		const amendment = submit === updateOrder;
		if (amendment && amendOrderId.value === '0') {
			showMessage('error', 'Order not updated: load an existing order first.');
			return;
		}
		if (!items.querySelector('input')) {
			status.textContent = 'Add at least one product.';
			showMessage('error', 'Order not ' + (amendment ? 'updated' : 'created') + ': add at least one product.');
			search.focus();
			return;
		}
		selectFallbackShippingChoice();
		createOrder.disabled = true;
		updateOrder.disabled = true;
		showMessage('info', amendment ? 'Updating order…' : 'Creating order…');
		saveDraft();
		const body = new FormData(form);
		body.set('order_action', amendment ? 'update' : 'create');
		body.set('amend_order_id', amendment ? amendOrderId.value : '0');
		post('hfc_fast_order_create', body, hfcFastOrder.createNonce)
			.then(function (response) {
				if (!response.success) {
					createOrder.disabled = false;
					updateOrder.disabled = amendOrderId.value === '0';
					showMessage('error', 'Order not ' + (amendment ? 'updated' : 'created') + ': ' + (typeof response.data === 'string' ? response.data : 'an unexpected error occurred.'));
					return;
				}
				createdOrder = response.data.id;
				createdOrderNumber = String(response.data.number || '');
				clearDraft(true);
				showMessage('success', 'Order #' + response.data.number + (amendment ? ' updated.' : ' created.') + ' Share this payment link with the customer:', response.data.paymentUrl);
				viewLink.href = response.data.viewUrl;
				viewLink.classList.add('button-primary');
				viewLink.removeAttribute('aria-disabled');
				emailButton.disabled = false;
			})
			.catch(function () {
				createOrder.disabled = false;
				updateOrder.disabled = amendOrderId.value === '0';
				showMessage('error', 'Order not ' + (amendment ? 'updated' : 'created') + ': the request failed. Check Orders before trying again.');
			});
	});

	emailButton.addEventListener('click', function () {
		if (!createdOrder) return;
		emailButton.disabled = true;
		const body = new FormData();
		body.set('order_id', String(createdOrder));
		post('hfc_fast_order_email', body)
			.then(function (response) {
				showMessage(response.success ? 'success' : 'error', response.success ? response.data : 'Email not sent: ' + response.data);
			})
			.catch(function () { showMessage('error', 'Email not sent: the request failed.'); })
			.then(function () { emailButton.disabled = false; });
	});

	function orderPreviewSnapshot() {
		function field(name) {
			const control = form.elements[name];
			return control ? control.value.trim() : '';
		}
		return {
			orderNumber: createdOrderNumber || loadedOrderNumber,
			customerName: [field('first_name'), field('last_name')].filter(Boolean).join(' '),
			customerNote: field('customer_note'),
			lines: Array.from(items.querySelectorAll('tr[data-hfc-product]')).map(function (row) {
				const product = JSON.parse(row.dataset.hfcProduct);
				return {
					id: product.id,
					name: product.full || product.name,
					image: product.image || '',
					quantity: row.querySelector('input[name^="items["]').value
				};
			}),
			custom: Array.from(items.querySelectorAll('tr[id^="hfc-custom-"]')).map(function (row) {
				return {
					index: row.id.replace('hfc-custom-', ''),
					name: row.querySelector('input[name^="custom["][name$="[name]"]').value.trim(),
					type: row.querySelector('input[name^="custom["][name$="[type]"]').value,
					quantity: row.querySelector('input[name^="custom["][name$="[qty]"]').value
				};
			})
		};
	}

	function appendPreviewText(doc, parent, tag, text) {
		const element = doc.createElement(tag);
		element.textContent = text;
		parent.appendChild(element);
		return element;
	}

	function buildOrderPreview(previewWindow, data, snapshot) {
		const doc = previewWindow.document;
		doc.head.replaceChildren();
		doc.body.replaceChildren();
		doc.title = 'Order preview';
		const email = hfcFastOrder.email || {};
		const validColor = function (value, fallback) {
			return /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(value || '') ? value : fallback;
		};
		const baseColor = validColor(email.baseColor, '#96588a');
		const backgroundColor = validColor(email.backgroundColor, '#f7f7f7');
		const bodyBackground = validColor(email.bodyBackground, '#ffffff');
		const textColor = validColor(email.textColor, '#3c3c3c');
		const headerTextColor = validColor(email.headerTextColor, '#ffffff');
		const viewport = doc.createElement('meta');
		viewport.name = 'viewport';
		viewport.content = 'width=device-width, initial-scale=1';
		doc.head.appendChild(viewport);
		const style = doc.createElement('style');
		style.textContent = 'body{margin:0;padding:32px 12px;font:14px/1.5 Arial,sans-serif;background:' + backgroundColor + ';color:' + textColor + '}#wrapper{width:100%;max-width:660px;margin:0 auto}#header{padding:32px 28px;background:' + baseColor + ';color:' + headerTextColor + ';text-align:center}#header img{display:inline-block;max-width:260px;max-height:90px;margin-bottom:12px}#header h1{margin:0;font-size:24px;font-weight:700}#body{background:' + bodyBackground + ';padding:32px 36px;border-radius:0 0 4px 4px;box-shadow:0 1px 4px rgba(0,0,0,.12)}h2{margin:28px 0 12px;color:' + baseColor + ';font-size:18px}.items{width:100%;border-collapse:collapse;margin:24px 0}.items th,.items td{padding:10px 8px;border:1px solid #e5e5e5;text-align:left;vertical-align:middle;overflow-wrap:anywhere}.items th{background:' + backgroundColor + ';font-weight:700}.items .number{text-align:right;white-space:nowrap}.product{display:flex;align-items:center;gap:12px}.product img{flex:0 0 48px;width:48px;height:48px;object-fit:contain}.product .hfc-custom-line-icon{display:inline-flex;flex:0 0 48px;width:48px;height:48px;align-items:center;justify-content:center;border-radius:4px;background:#f0f0f1;color:#2271b1}.product .hfc-custom-line-icon.is-special{background:transparent}.product .hfc-custom-line-icon svg{width:32px;height:32px;fill:none;stroke:currentColor;stroke-linecap:round;stroke-linejoin:round;stroke-width:1.8}.product .hfc-custom-line-icon.is-special svg{width:46px;height:46px;stroke:none}.totals{width:100%;max-width:340px;margin:20px 0 0 auto;border-collapse:collapse}.totals th,.totals td{padding:7px 8px;border-bottom:1px solid #e5e5e5}.totals th{text-align:left}.totals td{text-align:right;white-space:nowrap}.totals .grand th,.totals .grand td{color:' + baseColor + ';font-size:17px;border-bottom:0;font-weight:700}.addresses{display:flex;gap:36px;margin-top:28px}.address{flex:1;min-width:0}.address h2{margin-top:0}.address-content{line-height:1.7;overflow-wrap:anywhere;white-space:pre-line}.customer-note{padding:16px;background:' + backgroundColor + ';white-space:pre-wrap}.preview-note{margin:24px 0 0;padding-top:18px;border-top:1px solid #e5e5e5;color:#787878;font-size:12px;text-align:center}.actions{margin-top:18px;text-align:right}@media(max-width:560px){body{padding:0}#body{padding:24px 18px}.addresses{display:block}.address+ .address{margin-top:24px}.items{font-size:12px}.items th,.items td{padding:7px 5px}.items .number{white-space:normal}.product{gap:6px}.product img,.product .hfc-custom-line-icon{width:36px;height:36px;flex-basis:36px}.product .hfc-custom-line-icon svg{width:26px;height:26px}.product .hfc-custom-line-icon.is-special svg{width:34px;height:34px}.totals{max-width:none}}@media print{body{padding:0;background:#fff}#wrapper{max-width:none}#header,#body{box-shadow:none}.actions,.preview-note{display:none}}';
		doc.head.appendChild(style);
		const wrapper = doc.createElement('div');
		wrapper.id = 'wrapper';
		const header = doc.createElement('div');
		header.id = 'header';
		if (email.headerImage) {
			try {
				const imageUrl = new URL(email.headerImage, window.location.href);
				if (['http:', 'https:'].includes(imageUrl.protocol)) {
					const image = doc.createElement('img');
					image.src = imageUrl.href;
					image.alt = email.siteName || 'Store logo';
					header.appendChild(image);
				}
			} catch (error) {
				// Ignore an invalid configured email image.
			}
		} else {
			appendPreviewText(doc, header, 'h1', email.siteName || 'Store');
		}
		const bodyElement = doc.createElement('div');
		bodyElement.id = 'body';
		appendPreviewText(doc, bodyElement, 'h2', 'Invoice details');
		appendPreviewText(doc, bodyElement, 'p', snapshot.orderNumber ? 'Order number: #' + snapshot.orderNumber : 'Order number: Not assigned yet');
		appendPreviewText(doc, bodyElement, 'p', snapshot.customerName ? 'Hi ' + snapshot.customerName + ',' : 'Hi,');
		appendPreviewText(doc, bodyElement, 'p', 'Please review the details below. A payment link will be provided after the invoice is created.');

		const table = doc.createElement('table');
		table.className = 'items';
		const head = doc.createElement('thead');
		const headRow = doc.createElement('tr');
		['Product', 'Quantity', 'Price'].forEach(function (label, index) {
			const cell = appendPreviewText(doc, headRow, 'th', label);
			if (index > 0) cell.className = 'number';
		});
		head.appendChild(headRow);
		table.appendChild(head);
		const body = doc.createElement('tbody');
		const linesById = new Map(data.lines.map(function (line) { return [String(line.id), line]; }));
		snapshot.lines.forEach(function (item) {
			const line = linesById.get(String(item.id));
			if (!line) return;
			appendPreviewRow(doc, body, [item.name, item.quantity, line.gross], item.image);
		});
		snapshot.custom.forEach(function (item) {
			const values = data.custom[item.index];
			if (!values) return;
			appendPreviewRow(doc, body, [item.name, item.quantity, values.gross], '', item.type);
		});
		table.appendChild(body);
		bodyElement.appendChild(table);

		const totals = doc.createElement('table');
		totals.className = 'totals';
		[['Subtotal', data.subtotal], ['Fees', data.fees], ['Discount', data.discountAll], ['Shipping', data.shipping], ['VAT', data.taxTotal], ['Total', data.total]].forEach(function (entry, index) {
			const row = doc.createElement('tr');
			if (index === 5) row.className = 'grand';
			appendPreviewText(doc, row, 'th', entry[0]);
			appendPreviewText(doc, row, 'td', String(entry[1] || '—'));
			totals.appendChild(row);
		});
		bodyElement.appendChild(totals);

		const addresses = doc.createElement('div');
		addresses.className = 'addresses';
		const billing = doc.createElement('section');
		billing.className = 'address';
		appendPreviewText(doc, billing, 'h2', 'Billing address');
		appendPreviewText(doc, billing, 'div', data.billingAddress || '').className = 'address-content';
		if (data.billingEmail) appendPreviewText(doc, billing, 'div', data.billingEmail).className = 'address-content';
		if (data.billingPhone) appendPreviewText(doc, billing, 'div', data.billingPhone).className = 'address-content';
		const shipping = doc.createElement('section');
		shipping.className = 'address';
		appendPreviewText(doc, shipping, 'h2', 'Shipping address');
		appendPreviewText(doc, shipping, 'div', data.shippingAddress || '').className = 'address-content';
		addresses.append(billing, shipping);
		bodyElement.appendChild(addresses);
		if (snapshot.customerNote) {
			appendPreviewText(doc, bodyElement, 'h2', 'Customer note');
			appendPreviewText(doc, bodyElement, 'div', snapshot.customerNote).className = 'customer-note';
		}
		appendPreviewText(doc, bodyElement, 'p', 'Preview only — no customer email has been sent and no WooCommerce invoice has been created.').className = 'preview-note';
		wrapper.append(header, bodyElement);
		doc.body.appendChild(wrapper);
		const actions = doc.createElement('div');
		actions.className = 'actions';
		const print = appendPreviewText(doc, actions, 'button', 'Print');
		print.type = 'button';
		print.addEventListener('click', function () { previewWindow.print(); });
		wrapper.appendChild(actions);
		previewWindow.focus();
	}

	function appendPreviewRow(doc, body, values, imageUrl, markerType) {
		const row = doc.createElement('tr');
		values.forEach(function (value, index) {
			const cell = doc.createElement('td');
			if (index === 0 && (imageUrl || markerType)) {
				const product = doc.createElement('div');
				product.className = 'product';
				if (markerType) {
					product.appendChild(doc.importNode(customLineIcon(markerType), true));
				} else {
					try {
						const url = new URL(imageUrl, window.location.href);
						if (['http:', 'https:'].includes(url.protocol)) {
							const image = doc.createElement('img');
							image.src = url.href;
							image.alt = '';
							product.appendChild(image);
						}
					} catch (error) {
						// Ignore an invalid product thumbnail URL.
					}
				}
				appendPreviewText(doc, product, 'span', String(value || '—'));
				cell.appendChild(product);
			} else {
				cell.textContent = String(value || '—');
			}
			row.appendChild(cell);
			if (index > 0) cell.className = 'number';
		});
		body.appendChild(row);
	}

	previewButton.addEventListener('click', function () {
		if (!items.querySelector('input')) {
			showMessage('error', 'Add at least one product before previewing the order.');
			search.focus();
			return;
		}
		const previewWindow = window.open('', 'hfc-order-preview', 'width=900,height=800');
		if (!previewWindow) {
			showMessage('error', 'The preview window was blocked. Allow pop-ups for this site and try again.');
			return;
		}
		previewButton.disabled = true;
		previewWindow.document.body.textContent = 'Calculating order preview…';
		selectFallbackShippingChoice();
		const snapshot = orderPreviewSnapshot();
		post('hfc_fast_order_preview', new FormData(form))
			.then(function (response) {
				if (!response.success) throw new Error(typeof response.data === 'string' ? response.data : 'Unable to calculate the preview.');
				if (previewWindow.closed) return;
				buildOrderPreview(previewWindow, response.data, snapshot);
			})
			.catch(function (error) {
				if (!previewWindow.closed) previewWindow.document.body.textContent = error.message || 'Unable to calculate the preview.';
			})
			.then(function () { previewButton.disabled = false; });
	});

	document.getElementById('hfc-new-order').addEventListener('click', function (event) {
		if (event.button !== 0 || event.ctrlKey || event.metaKey || event.shiftKey || event.altKey) return;
		clearDraft(true);
	});

	const customerSearch = document.getElementById('hfc-customer-search');
	const customerResults = document.getElementById('hfc-customer-results');
	const customerId = document.getElementById('hfc-customer-id');
	const customerSelected = document.getElementById('hfc-customer-selected');
	const fields = ['first_name', 'last_name', 'email', 'phone', 'address_1', 'address_2', 'city', 'postcode', 'country', 'state'];
	const shippingFields = ['ship_first_name', 'ship_last_name', 'ship_address_1', 'ship_address_2', 'ship_city', 'ship_postcode', 'ship_state', 'ship_country'];
	let customerTimer;
	let customerSequence = 0;
	const customerCache = new Map();

	function resetField(name) {
		const field = form.elements[name];
		if (!field) return;
		if (field instanceof HTMLSelectElement) {
			Array.from(field.options).forEach(function (option) {
				option.selected = option.defaultSelected;
			});
			return;
		}
		field.value = '';
	}

	function loadCustomer(customer) {
		customerId.value = String(customer.id);
		fields.forEach(function (name) {
			const input = form.elements[name];
			if (input) input.value = customer[name] || '';
		});
		customerSearch.value = customer.label;
		customerSelected.textContent = 'Customer: ' + customer.label;
		customerResults.replaceChildren();
		schedulePreview();
	}

	function renderCustomers(customers) {
		customerResults.replaceChildren();
		if (!customers.length) {
			customerResults.textContent = 'No customers found.';
			return;
		}
		customers.forEach(function (customer) {
			const button = document.createElement('button');
			button.type = 'button';
			button.className = 'button';
			button.setAttribute('role', 'option');
			button.textContent = customer.label;
			button.addEventListener('click', function () { loadCustomer(customer); });
			customerResults.appendChild(button);
		});
	}

	function searchCustomers() {
		const current = ++customerSequence;
		const term = customerSearch.value.trim();
		if (term.length < 2) {
			customerResults.replaceChildren();
			return;
		}
		const cacheKey = term.toLowerCase();
		if (customerCache.has(cacheKey)) {
			renderCustomers(customerCache.get(cacheKey));
			return;
		}
		customerResults.textContent = 'Searching…';
		get('hfc_fast_order_customers', term)
			.then(function (response) {
				if (current !== customerSequence) return;
				if (!response.success) throw new Error('Search failed');
				customerCache.set(cacheKey, response.data);
				renderCustomers(response.data);
			})
			.catch(function () {
				if (current === customerSequence) customerResults.textContent = 'Unable to search customers.';
			});
	}

	customerSearch.addEventListener('input', function () {
		clearTimeout(customerTimer);
		customerSequence++;
		customerResults.textContent = customerSearch.value.trim() ? 'Searching…' : '';
		customerTimer = setTimeout(searchCustomers, 75);
	});

	customerSearch.addEventListener('keydown', function (event) {
		if (event.key === 'Escape') {
			clearTimeout(customerTimer);
			customerSequence++;
			customerResults.replaceChildren();
		} else if (event.key === 'ArrowDown') {
			const first = customerResults.querySelector('button');
			if (first) {
				event.preventDefault();
				first.focus();
			}
		} else if (event.key === 'Enter') {
			const first = customerResults.querySelector('button');
			if (first) {
				event.preventDefault();
				first.click();
			}
		}
	});

	document.getElementById('hfc-customer-clear').addEventListener('click', function () {
		clearTimeout(customerTimer);
		customerSequence++;
		customerId.value = '0';
		customerSelected.textContent = 'Guest customer';
		customerResults.replaceChildren();
		customerSearch.value = '';
		fields.concat(shippingFields).forEach(resetField);
		document.getElementById('hfc-ship-different').checked = false;
		document.getElementById('hfc-ship-fields').hidden = true;
		postcodeLookups.forEach(function (lookup) { lookup.clear(false); });
		schedulePreview();
	});

	function parsePostcodeInput(value) {
		const match = value.trim().toUpperCase().match(/^((?:GIR\s*0AA|[A-Z]{1,2}\d[A-Z\d]?\s*\d[A-Z]{2}))(?:\s+(\d+))?$/);
		return match ? { postcode: match[1].trim(), selection: Number(match[2] || 0) } : { postcode: '', selection: 0 };
	}

	function addressMatchesSelection(address, selection) {
		if (!selection) return false;
		const number = String(selection);
		const line = String(address.address_1 || '');
		const match = line.match(/^(\d+)(?:\s*[-/]\s*(\d+))?\b/);
		if (!match) return false;
		const start = Number(match[1]);
		const end = match[2] ? Number(match[2]) : start;
		return Number(number) >= start && Number(number) <= end;
	}

	const postcodeCache = new Map();

	function createPostcodeLookup(config) {
		const postcodeInput = document.getElementById(config.input);
		const postcodeClear = document.getElementById(config.clear);
		const postcodeResults = document.getElementById(config.results);
		const postcodeStatus = document.getElementById(config.status);
		let postcodeAddresses = [];
		let postcodeTimer;
		let postcodeSequence = 0;

		function field(name) {
			return form.elements[config.prefix + name];
		}

		function selectPostcodeAddress(address) {
			field('address_1').value = address.address_1;
			field('address_2').value = address.address_2;
			field('city').value = address.city;
			field('state').value = address.county;
			postcodeInput.value = address.postcode;
			field('country').value = 'GB';
			postcodeResults.replaceChildren();
			postcodeResults.hidden = true;
			postcodeStatus.textContent = 'Address selected.';
			schedulePreview();
		}

		function renderPostcodeAddresses(addresses) {
			postcodeAddresses = addresses;
			postcodeResults.replaceChildren();
			const selectedNumber = parsePostcodeInput(postcodeInput.value).selection;
			postcodeAddresses.forEach(function (address) {
				const button = document.createElement('button');
				button.type = 'button';
				button.className = 'button';
				button.setAttribute('role', 'option');
				button.textContent = address.label;
				if (addressMatchesSelection(address, selectedNumber)) {
					button.classList.add('is-selected');
					button.setAttribute('aria-selected', 'true');
					setTimeout(function () {
						button.focus();
						button.scrollIntoView({ block: 'nearest' });
					}, 0);
				}
				button.addEventListener('click', function () {
					selectPostcodeAddress(address);
				});
				button.addEventListener('keydown', function (event) {
					const buttons = Array.from(postcodeResults.querySelectorAll('button'));
					const current = buttons.indexOf(button);
					let next = current;
					if (event.key === 'ArrowDown') next = Math.min(buttons.length - 1, current + 1);
					else if (event.key === 'ArrowUp') next = current > 0 ? current - 1 : -1;
					else if (event.key === 'Escape') {
						event.preventDefault();
						postcodeInput.focus();
						return;
					} else return;
					event.preventDefault();
					if (next < 0) postcodeInput.focus();
					else buttons[next].focus();
				});
				postcodeResults.appendChild(button);
			});
			postcodeResults.hidden = false;
			const selectedFound = !selectedNumber || postcodeAddresses.some(function (address) { return addressMatchesSelection(address, selectedNumber); });
			postcodeStatus.textContent = selectedFound
				? postcodeAddresses.length + (postcodeAddresses.length === 1 ? ' address found.' : ' addresses found.')
				: 'Building ' + selectedNumber + ' is not in the result list.';
		}

		function lookupPostcode() {
			const postcode = parsePostcodeInput(postcodeInput.value).postcode;
			if (!postcode) {
				postcodeStatus.textContent = 'Enter a postcode.';
				postcodeResults.hidden = true;
				postcodeInput.focus();
				return;
			}
			const cacheKey = postcode.replace(/\s+/g, '').toUpperCase();
			if (postcodeCache.has(cacheKey)) {
				renderPostcodeAddresses(postcodeCache.get(cacheKey));
				return;
			}
			const current = ++postcodeSequence;
			const body = new FormData();
			body.set('postcode', postcode);
			postcodeStatus.textContent = 'Searching…';
			postcodeResults.hidden = true;
			post('hfc_ideal_postcode_lookup', body)
				.then(function (response) {
					if (current !== postcodeSequence) return;
					if (!response.success) throw new Error(typeof response.data === 'string' ? response.data : 'Address lookup failed.');
					postcodeCache.set(cacheKey, response.data);
					renderPostcodeAddresses(response.data);
				})
				.catch(function (error) {
					if (current !== postcodeSequence) return;
					postcodeAddresses = [];
					postcodeResults.hidden = true;
					postcodeStatus.textContent = error.message;
				});
		}

		function clear(focus) {
			clearTimeout(postcodeTimer);
			postcodeSequence++;
			['address_1', 'address_2', 'city', 'state'].forEach(function (name) {
				const addressField = field(name);
				if (addressField) addressField.value = '';
			});
			postcodeInput.value = '';
			postcodeAddresses = [];
			postcodeResults.replaceChildren();
			postcodeResults.hidden = true;
			postcodeStatus.textContent = focus ? 'Address selection cleared.' : '';
			if (focus) postcodeInput.focus();
			schedulePreview();
		}

		postcodeClear.addEventListener('click', function () { clear(true); });
		postcodeInput.addEventListener('input', function () {
			clearTimeout(postcodeTimer);
			postcodeSequence++;
			postcodeResults.replaceChildren();
			postcodeResults.hidden = true;
			postcodeStatus.textContent = postcodeInput.value.trim() ? 'Searching…' : '';
			const postcode = parsePostcodeInput(postcodeInput.value).postcode.replace(/\s+/g, '');
			if (!/^(?:GIR0AA|[A-Z]{1,2}\d[A-Z\d]?\d[A-Z]{2})$/.test(postcode)) return;
			postcodeTimer = setTimeout(lookupPostcode, 100);
		});
		postcodeInput.addEventListener('keydown', function (event) {
			if (event.key === 'ArrowDown') {
				const first = postcodeResults.querySelector('button');
				if (first) {
					event.preventDefault();
					first.focus();
				}
			} else if (event.key === 'Enter') {
				event.preventDefault();
				clearTimeout(postcodeTimer);
				lookupPostcode();
			}
		});

		return { clear: clear };
	}

	const postcodeLookups = [
		createPostcodeLookup({
			input: 'hfc-postcode',
			clear: 'hfc-postcode-clear',
			results: 'hfc-postcode-results',
			status: 'hfc-postcode-status',
			prefix: ''
		}),
		createPostcodeLookup({
			input: 'hfc-ship-postcode',
			clear: 'hfc-ship-postcode-clear',
			results: 'hfc-ship-postcode-results',
			status: 'hfc-ship-postcode-status',
			prefix: 'ship_'
		})
	];

	const shipToggle = document.getElementById('hfc-ship-different');
	shipToggle.addEventListener('change', function () {
		document.getElementById('hfc-ship-fields').hidden = !shipToggle.checked;
	});

	const customPanel = document.getElementById('hfc-custom-panel');
	const customError = document.getElementById('hfc-custom-error');
	let customIndex = 0;

	document.getElementById('hfc-custom-toggle').addEventListener('click', function () {
		customPanel.hidden = !customPanel.hidden;
		if (!customPanel.hidden) document.getElementById('hfc-custom-name').focus();
	});
	document.getElementById('hfc-custom-type').addEventListener('change', function (event) {
		document.getElementById('hfc-custom-qty').hidden = event.target.value === 'fee';
	});

	document.getElementById('hfc-custom-add').addEventListener('click', function () {
		const type = document.getElementById('hfc-custom-type').value;
		const name = document.getElementById('hfc-custom-name').value.trim();
		const amount = document.getElementById('hfc-custom-amount').value.trim();
		const qty = type === 'fee' ? '1' : document.getElementById('hfc-custom-qty').value.trim();
		const taxable = document.getElementById('hfc-custom-taxable').checked;
		const validAmount = type === 'fee'
			? /^-?\d{1,8}(\.\d{1,2})?$/.test(amount) && Number(amount) !== 0
			: /^\d{1,8}(\.\d{1,2})?$/.test(amount) && Number(amount) > 0;
		if (!name || !validAmount || !/^\d+$/.test(qty) || Number(qty) < 1 || Number(qty) > 10000) {
			customError.textContent = 'Enter a name, a positive amount and a valid quantity.';
			return;
		}
		customError.textContent = '';
		const index = customIndex++;
		const prefix = 'custom[' + index + ']';
		const row = document.createElement('tr');
		row.id = 'hfc-custom-' + index;
		const nameCell = document.createElement('td');
		const line = document.createElement('div');
		line.className = 'hfc-custom-line';
		const details = document.createElement('div');
		const nameInput = document.createElement('input');
		nameInput.type = 'text';
		nameInput.className = 'hfc-custom-name-input';
		nameInput.name = prefix + '[name]';
		nameInput.value = name;
		nameInput.required = true;
		nameInput.maxLength = 200;
		nameInput.setAttribute('aria-label', 'Name for ' + (type === 'fee' ? 'fee' : 'custom product'));
		details.append(nameInput, type === 'fee' ? ' (fee)' : ' (custom product)', taxable ? '' : ' — no tax');
		line.appendChild(customLineIcon(type));
		line.appendChild(details);
		nameCell.appendChild(line);
		const typeInput = document.createElement('input');
		typeInput.type = 'hidden';
		typeInput.name = prefix + '[type]';
		typeInput.value = type;
		nameCell.appendChild(typeInput);
		if (taxable) {
			const hidden = document.createElement('input');
			hidden.type = 'hidden';
			hidden.name = prefix + '[taxable]';
			hidden.value = '1';
			nameCell.appendChild(hidden);
		}
		const price = document.createElement('td');
		const discountCell = document.createElement('td');
		if (type !== 'fee') {
			discountCell.appendChild(lineDiscountControl(prefix + '[discount]', prefix + '[discount_type]', name));
		}
		price.className = 'hfc-price';
		const amountInput = document.createElement('input');
		amountInput.type = 'number';
		amountInput.className = 'hfc-price-input';
		amountInput.name = prefix + '[amount]';
		amountInput.min = type === 'fee' ? '' : '0.01';
		amountInput.step = '0.01';
		amountInput.value = amount;
		amountInput.required = true;
		amountInput.setAttribute('aria-label', 'Amount for ' + name);
		price.appendChild(amountInput);
		const qtyCell = document.createElement('td');
		if (type === 'fee') {
			const hidden = document.createElement('input');
			hidden.type = 'hidden';
			hidden.name = prefix + '[qty]';
			hidden.value = '1';
			qtyCell.append('× 1', hidden);
		} else {
			const quantity = document.createElement('input');
			quantity.type = 'number';
			quantity.name = prefix + '[qty]';
			quantity.min = '1';
			quantity.max = '10000';
			quantity.step = '1';
			quantity.value = qty;
			quantity.required = true;
			quantity.setAttribute('aria-label', 'Quantity for ' + name);
			qtyCell.append('× ', quantity);
		}
		const vat = document.createElement('td');
		vat.className = 'hfc-line-tax';
		vat.textContent = '—';
		const gross = document.createElement('td');
		gross.className = 'hfc-line-gross';
		gross.textContent = '—';
		const discountAmount = document.createElement('td');
		discountAmount.className = 'hfc-line-discount-amount';
		discountAmount.textContent = '—';
		const net = document.createElement('td');
		net.className = 'hfc-line-net';
		net.textContent = '—';
		const subtotal = document.createElement('td');
		subtotal.className = 'hfc-line-subtotal';
		subtotal.textContent = '—';
		const removeCell = document.createElement('td');
		const remove = document.createElement('button');
		remove.type = 'button';
		remove.className = 'button hfc-remove-line';
		remove.textContent = '×';
		remove.setAttribute('aria-label', 'Remove ' + name);
		remove.addEventListener('click', function () {
			row.remove();
			empty.hidden = items.querySelectorAll('input').length > 0;
			schedulePreview(0);
		});

		removeCell.appendChild(remove);
		row.append(nameCell, discountCell, price, qtyCell, subtotal, discountAmount, net, vat, gross, removeCell);
		items.appendChild(row);
		empty.hidden = true;
		document.getElementById('hfc-custom-name').value = '';
		document.getElementById('hfc-custom-amount').value = '';
		schedulePreview(0);
	});

	function loadOrder(order) {
		const updateable = Boolean(order.updateable);
		amendOrderId.value = updateable ? String(order.id) : '0';
		loadedOrderNumber = updateable ? String(order.number || '') : '';
		document.getElementById('hfc-existing-order').value = String(order.number);
		updateOrder.disabled = !updateable;
		customerId.value = String(order.customer_id || 0);
		fields.forEach(function (name) {
			if (form.elements[name]) form.elements[name].value = order.billing[name] || '';
		});
		shippingFields.forEach(function (name) {
			const source = name.replace(/^ship_/, '');
			if (form.elements[name]) form.elements[name].value = order.shipping[source] || '';
		});
		customerSelected.textContent = updateable
			? 'Updating order #' + order.number
			: 'Order #' + order.number + ' loaded as a new order template';
		document.getElementById('hfc-ship-different').checked = Boolean(order.ship_different);
		document.getElementById('hfc-ship-fields').hidden = !order.ship_different;
		document.getElementById('hfc-customer-note').value = order.customer_note || '';
		document.getElementById('hfc-private-note').value = '';
		form.elements.coupons.value = order.coupons || '';
		form.elements.discount_amount.value = order.discount || '';
		const discountType = form.querySelector('input[name="discount_type"][value="' + (order.discount_type || 'fixed') + '"]');
		if (discountType) discountType.checked = true;
		form.elements.shipping_manual.value = order.shipping_manual || '';
		shippingChoiceTouched = true;
		document.getElementById('hfc-shipping-choice-touched').value = '1';
		document.getElementById('hfc-shipping-choice-fallback').value = order.shipping_choice || 'none';
		items.querySelectorAll('tr:not(#hfc-empty)').forEach(function (row) { row.remove(); });
		empty.hidden = false;
		order.items.forEach(function (saved) {
			addProduct(saved.product);
			const row = document.getElementById('hfc-item-' + saved.product.id);
			if (!row) return;
			const quantity = row.querySelector('input[name^="items["]');
			const price = row.querySelector('input[name^="item_prices["]');
			const discount = row.querySelector('.hfc-discount-input');
			const type = row.querySelector('input[name^="item_discount_types["][value="fixed"]');
			if (quantity) quantity.value = saved.quantity;
			if (price) price.value = saved.price;
			if (discount) discount.value = saved.discount || '0';
			if (type) {
				type.checked = true;
				discount.max = '';
			}
		});
		order.custom.forEach(function (line) {
			document.getElementById('hfc-custom-type').value = line.type === 'fee' ? 'fee' : 'product';
			document.getElementById('hfc-custom-name').value = line.name || '';
			document.getElementById('hfc-custom-amount').value = line.amount || '';
			document.getElementById('hfc-custom-qty').value = line.qty || '1';
			document.getElementById('hfc-custom-taxable').checked = Boolean(line.taxable);
			document.getElementById('hfc-custom-add').click();
			const lastRow = items.querySelector('tr[id^="hfc-custom-"]:last-child');
			const discount = lastRow ? lastRow.querySelector('.hfc-discount-input') : null;
			const type = lastRow ? lastRow.querySelector('input[name^="custom["][name$="[discount_type]"][value="fixed"]') : null;
			if (discount) discount.value = line.discount || '0';
			if (type) {
				type.checked = true;
				discount.max = '';
			}
		});
		createdOrder = 0;
		createdOrderNumber = '';
		createOrder.disabled = false;
		emailButton.disabled = true;
		viewLink.removeAttribute('href');
		viewLink.classList.remove('button-primary');
		viewLink.setAttribute('aria-disabled', 'true');
		showMessage(
			'success',
			updateable
				? 'Order #' + order.number + ' loaded for update.'
				: 'Order #' + order.number + ' loaded as a template. Use Create new order to create a separate order.'
		);
		schedulePreview(0);
	}

	function requestOrder(orderNumber, loadAsTemplate) {
		const input = document.getElementById('hfc-existing-order');
		const button = document.getElementById('hfc-load-order');
		orderNumber = String(orderNumber || input.value).trim();
		if (!orderNumber) {
			input.focus();
			return;
		}
		button.disabled = true;
		const params = new URLSearchParams({
			action: 'hfc_fast_order_load',
			nonce: hfcFastOrder.nonce,
			order_number: orderNumber
		});
		if (loadAsTemplate) params.set('load_as_template', '1');
		fetch(hfcFastOrder.ajaxUrl + '?' + params.toString(), { credentials: 'same-origin' })
			.then(function (response) {
				if (!response.ok) throw new Error('Request failed');
				return response.json();
			})
			.then(function (response) {
				if (!response.success) throw new Error(typeof response.data === 'string' ? response.data : 'Unable to load order.');
				input.value = String(orderNumber);
				loadOrder(response.data);
				document.getElementById('hfc-order-search').value = '';
				document.getElementById('hfc-order-results').replaceChildren();
			})
			.catch(function (error) {
				showMessage('error', error.message || 'Unable to load order.');
			})
			.then(function () { button.disabled = false; });
	}

	document.getElementById('hfc-load-order').addEventListener('click', function () { requestOrder(); });
	document.getElementById('hfc-existing-order').addEventListener('keydown', function (event) {
		if (event.key === 'Enter') {
			event.preventDefault();
			requestOrder();
		}
	});

	const orderSearch = document.getElementById('hfc-order-search');
	const orderResults = document.getElementById('hfc-order-results');
	let orderSearchTimer;
	let orderSearchSequence = 0;
	const orderSearchCache = new Map();

	function renderOrders(orders) {
		orderResults.replaceChildren();
		if (!orders.length) {
			orderResults.textContent = 'No existing orders found.';
			return;
		}
		orders.forEach(function (order) {
			const button = document.createElement('button');
			button.type = 'button';
			button.className = 'button';
			button.setAttribute('role', 'option');
			button.textContent = order.label;
			button.addEventListener('click', function () { requestOrder(order.number, true); });
			orderResults.appendChild(button);
		});
	}

	function searchOrders() {
		const current = ++orderSearchSequence;
		const term = orderSearch.value.trim();
		if (term.length < 2) {
			orderResults.replaceChildren();
			return;
		}
		const cacheKey = term.toLowerCase();
		if (orderSearchCache.has(cacheKey)) {
			renderOrders(orderSearchCache.get(cacheKey));
			return;
		}
		orderResults.textContent = 'Searching…';
		get('hfc_fast_order_search', term)
			.then(function (response) {
				if (current !== orderSearchSequence) return;
				if (!response.success) throw new Error('Search failed');
				orderSearchCache.set(cacheKey, response.data);
				renderOrders(response.data);
			})
			.catch(function () {
				if (current === orderSearchSequence) orderResults.textContent = 'Unable to search orders.';
			});
	}

	orderSearch.addEventListener('input', function () {
		clearTimeout(orderSearchTimer);
		orderSearchSequence++;
		orderResults.textContent = orderSearch.value.trim() ? 'Searching…' : '';
		orderSearchTimer = setTimeout(searchOrders, 150);
	});

	orderSearch.addEventListener('keydown', function (event) {
		if (event.key === 'Escape') {
			clearTimeout(orderSearchTimer);
			orderSearchSequence++;
			orderResults.replaceChildren();
		} else if (event.key === 'ArrowDown') {
			const first = orderResults.querySelector('button');
			if (first) {
				event.preventDefault();
				first.focus();
			}
		} else if (event.key === 'Enter') {
			const first = orderResults.querySelector('button');
			if (first) {
				event.preventDefault();
				first.click();
			}
		}
	});

	function restoreDraft() {
		let draft;
		try {
			const saved = sessionStorage.getItem(hfcFastOrder.draftKey);
			if (!saved) return;
			draft = JSON.parse(saved);
		} catch (error) {
			document.getElementById('hfc-draft-status').textContent = 'The saved order draft could not be restored.';
			return;
		}
		if (!draft || draft.version !== draftVersion || !Array.isArray(draft.controls) ||
			!Number.isFinite(draft.updated) || Date.now() - draft.updated > draftMaxAge) {
			clearDraft();
			return;
		}
		const controlsByName = new Map();
		draft.controls.forEach(function (saved) {
			if (!controlsByName.has(saved.name)) controlsByName.set(saved.name, []);
			controlsByName.get(saved.name).push(saved);
		});
		controlsByName.forEach(function (savedValues, name) {
			const controls = Array.from(form.querySelectorAll('input[name], select[name], textarea[name]'))
				.filter(function (control) { return control.name === name; });
			controls.forEach(function (control) {
				const saved = (control.type === 'radio' || control.type === 'checkbox')
					? savedValues.find(function (value) { return value.value === control.value; })
					: savedValues[0];
				if (!saved) {
					if (control.type === 'radio' || control.type === 'checkbox') control.checked = false;
					return;
				}
				if (control.type === 'radio' || control.type === 'checkbox') control.checked = Boolean(saved.checked);
				else control.value = saved.value;
			});
		});
		const restoredProducts = Array.isArray(draft.products) ? draft.products : [];
		restoredProducts.forEach(function (saved) {
			if (!saved || !saved.product || !saved.product.id) return;
			addProduct(saved.product);
			const row = document.getElementById('hfc-item-' + saved.product.id);
			if (!row) return;
			const quantity = row.querySelector('input[name^="items["]');
			const price = row.querySelector('input[name^="item_prices["]');
			const discount = row.querySelector('.hfc-discount-input');
			const type = row.querySelector('input[name^="item_discount_types["][value="' + (saved.discountType === 'fixed' ? 'fixed' : 'percent') + '"]');
			if (quantity) quantity.value = saved.quantity || '1';
			if (price) price.value = saved.price !== undefined ? saved.price : productPrice(saved.product);
			if (discount) discount.value = saved.discount || '0';
			if (type) {
				type.checked = true;
				discount.max = type.value === 'percent' ? '100' : '';
			}

		});
		const restoredCustom = Array.isArray(draft.custom) ? draft.custom : [];
		restoredCustom.forEach(function (line) {
			document.getElementById('hfc-custom-type').value = line.type === 'fee' ? 'fee' : 'product';
			document.getElementById('hfc-custom-name').value = line.name || '';
			document.getElementById('hfc-custom-amount').value = line.amount || '';
			document.getElementById('hfc-custom-qty').value = line.qty || '1';
			document.getElementById('hfc-custom-taxable').checked = Boolean(line.taxable);
			document.getElementById('hfc-custom-add').click();
			const lastRow = items.querySelector('tr[id^="hfc-custom-"]:last-child');
			const discount = lastRow ? lastRow.querySelector('.hfc-discount-input') : null;
			const type = lastRow ? lastRow.querySelector('input[name^="custom["][name$="[discount_type]"][value="' + (line.discount_type === 'fixed' ? 'fixed' : 'percent') + '"]') : null;
			if (discount) discount.value = line.discount || '0';
			if (type) {
				type.checked = true;
				discount.max = type.value === 'percent' ? '100' : '';
			}
		});
		shippingChoiceTouched = document.getElementById('hfc-shipping-choice-touched').value === '1';
		if (amendOrderId.value !== '0') {
			updateOrder.disabled = false;
			loadedOrderNumber = typeof draft.loadedOrderNumber === 'string' ? draft.loadedOrderNumber : '';
			customerSelected.textContent = 'Updating existing order #' + (document.getElementById('hfc-existing-order').value || amendOrderId.value);
		}
		document.getElementById('hfc-ship-fields').hidden = !shipToggle.checked;
		const selectedCustomer = document.getElementById('hfc-customer-id').value;
		if (amendOrderId.value === '0' && selectedCustomer && selectedCustomer !== '0') {
			customerSelected.textContent = 'Selected customer restored from draft.';
		}
		document.getElementById('hfc-draft-status').textContent = 'Saved order draft restored.';
		schedulePreview(0);
	}

	window.addEventListener('pagehide', saveDraft);
	document.addEventListener('visibilitychange', function () {
		if (document.visibilityState === 'hidden') saveDraft();
	});

	if (hfcFastOrder.orderId) clearDraft(true);
	else restoreDraft();
	loadProducts();
}());
