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

	function addProduct(product) {
		const existing = document.getElementById('hfc-item-' + product.id);
		if (existing) {
			const quantity = existing.querySelector('input[type="number"]');
			quantity.value = Math.min(10000, Number(quantity.value || 0) + 1);
			return;
		}
		const row = document.createElement('p');
		row.id = 'hfc-item-' + product.id;
		const label = document.createElement('label');
		label.textContent = product.label + ' — Quantity ';
		const quantity = document.createElement('input');
		quantity.type = 'number';
		quantity.name = 'items[' + product.id + ']';
		quantity.min = '1';
		quantity.max = '10000';
		quantity.step = '1';
		quantity.value = '1';
		quantity.required = true;
		label.appendChild(quantity);
		const remove = document.createElement('button');
		remove.type = 'button';
		remove.className = 'button';
		remove.textContent = 'Remove';
		remove.addEventListener('click', function () {
			row.remove();
			empty.hidden = items.querySelectorAll('input').length > 0;
		});
		row.append(label, ' ', remove);
		items.appendChild(row);
		empty.hidden = true;
	}

	function loadProducts() {
		const current = ++sequence;
		const params = new URLSearchParams({
			action: 'hfc_fast_order_products',
			nonce: hfcFastOrder.nonce,
			term: search.value.trim()
		});
		status.textContent = 'Loading products…';
		fetch(hfcFastOrder.ajaxUrl + '?' + params.toString(), { credentials: 'same-origin' })
			.then(function (response) {
				if (!response.ok) throw new Error('Search failed');
				return response.json();
			})
			.then(function (response) {
				if (current !== sequence) return;
				if (!response.success || !Array.isArray(response.data)) throw new Error('Search failed');
				results.replaceChildren();
				status.textContent = response.data.length ? (search.value.trim() ? 'Search results:' : 'Popular products from previous fast orders:') : 'No products found.';
				response.data.forEach(function (product) {
					const button = document.createElement('button');
					button.type = 'button';
					button.className = 'button';
					button.textContent = 'Add ' + product.label;
					button.addEventListener('click', function () { addProduct(product); });
					const line = document.createElement('p');
					line.appendChild(button);
					results.appendChild(line);
				});
			})
			.catch(function () {
				if (current !== sequence) return;
				results.replaceChildren();
				status.textContent = 'Unable to load products. Please try again.';
			});
	}

	search.addEventListener('input', function () {
		clearTimeout(timer);
		sequence++;
		timer = setTimeout(loadProducts, 250);
	});
	form.addEventListener('submit', function (event) {
		if (!items.querySelector('input')) {
			event.preventDefault();
			status.textContent = 'Add at least one product.';
			search.focus();
			return;
		}
		form.querySelector('input[type="submit"]').disabled = true;
	});
	loadProducts();
}());
