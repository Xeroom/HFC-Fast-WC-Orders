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
		const row = document.createElement('tr');
		row.id = 'hfc-item-' + product.id;
		const name = document.createElement('td');
		name.textContent = product.name;
		const price = document.createElement('td');
		price.textContent = product.price;
		const qtyCell = document.createElement('td');
		const quantity = document.createElement('input');
		quantity.type = 'number';
		quantity.name = 'items[' + product.id + ']';
		quantity.min = '1';
		quantity.max = '10000';
		quantity.step = '1';
		quantity.value = '1';
		quantity.required = true;
		quantity.setAttribute('aria-label', 'Quantity for ' + product.name);
		qtyCell.appendChild(quantity);
		const removeCell = document.createElement('td');
		const remove = document.createElement('button');
		remove.type = 'button';
		remove.className = 'button';
		remove.textContent = 'Remove';
		remove.addEventListener('click', function () {
			row.remove();
			empty.hidden = items.querySelectorAll('input').length > 0;
		});
		removeCell.appendChild(remove);
		row.append(name, price, qtyCell, removeCell);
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
					button.textContent = product.name + ' — ' + product.price;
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
		if (form.querySelector('input[name="customer_type"]:checked').value === 'existing' && customerId.value === '0') {
			event.preventDefault();
			customerSelected.textContent = 'Select a customer or choose Guest.';
			customerSearch.focus();
			return;
		}
		if (!items.querySelector('input')) {
			event.preventDefault();
			status.textContent = 'Add at least one product.';
			search.focus();
			return;
		}
		form.querySelector('input[type="submit"]').disabled = true;
	});
	loadProducts();

	const lookup = document.getElementById('hfc-lookup');
	const customerSearch = document.getElementById('hfc-customer-search');
	const customerResults = document.getElementById('hfc-customer-results');
	const customerId = document.getElementById('hfc-customer-id');
	const customerSelected = document.getElementById('hfc-customer-selected');
	const fields = ['first_name', 'last_name', 'email', 'phone', 'address_1', 'city', 'postcode', 'country', 'state'];
	let customerTimer;
	let customerSequence = 0;

	function setCustomerType(type) {
		const existing = type === 'existing';
		lookup.hidden = !existing;
		if (!existing) {
			customerId.value = '0';
			customerSelected.textContent = '';
			customerResults.replaceChildren();
		}
	}

	form.querySelectorAll('input[name="customer_type"]').forEach(function (radio) {
		radio.addEventListener('change', function () { setCustomerType(radio.value); });
	});

	customerSearch.addEventListener('input', function () {
		clearTimeout(customerTimer);
		const current = ++customerSequence;
		customerTimer = setTimeout(function () {
			const params = new URLSearchParams({
				action: 'hfc_fast_order_customers',
				nonce: hfcFastOrder.nonce,
				term: customerSearch.value.trim()
			});
			fetch(hfcFastOrder.ajaxUrl + '?' + params.toString(), { credentials: 'same-origin' })
				.then(function (response) {
					if (!response.ok) throw new Error('Search failed');
					return response.json();
				})
				.then(function (response) {
					if (current !== customerSequence || !response.success) return;
					customerResults.replaceChildren();
					if (!response.data.length) {
						customerResults.textContent = 'No customers found.';
						return;
					}
					response.data.forEach(function (customer) {
						const button = document.createElement('button');
						button.type = 'button';
						button.className = 'button';
						button.textContent = customer.label;
						button.addEventListener('click', function () {
							customerId.value = String(customer.id);
							fields.forEach(function (name) {
								const input = form.elements[name];
								if (input && customer[name]) input.value = customer[name];
							});
							customerSelected.textContent = 'Selected: ' + customer.label;
							customerResults.replaceChildren();
						});
						customerResults.appendChild(button);
					});
				})
				.catch(function () {
					if (current === customerSequence) customerResults.textContent = 'Unable to search customers.';
				});
		}, 250);
	});
}());
