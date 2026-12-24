/* Enhancements for the Clean filter bar, native fields, and classic sections. */
(() => {
	'use strict';

	const labels = window.icEpcCleanDesign;
	const narrow = window.matchMedia('(max-width: 640px)');
	const filterBars = new WeakMap();
	const tabGroups = new WeakSet();
	let nextId = 0;
	let pendingFocus;
	let ajaxCompleted = false;
	let ajaxColumns;
	let refreshFrame;

	function setDisclosure(state, open) {
		state.button.setAttribute('aria-expanded', String(open));
		state.panel.hidden = !open;
	}

	function filterBar(bar) {
		let state = filterBars.get(bar);
		if (!state) {
			const button = document.createElement('button');
			const panel = document.createElement('div');
			button.type = 'button';
			button.className = 'ic-clean-filter-button';
			button.textContent = labels.filter;
			panel.className = 'ic-clean-filter-panel';
			panel.id = 'ic-clean-filters-' + ++nextId;
			button.setAttribute('aria-controls', panel.id);
			state = {button, panel, positions: new Map()};
			setDisclosure(state, false);
			button.hidden = true;
			bar.append(button, panel);
			filterBars.set(bar, state);
			button.addEventListener('click', () => setDisclosure(state, panel.hidden));
			bar.addEventListener('keydown', event => {
				if (event.key === 'Escape' && !panel.hidden) {
					event.preventDefault();
					setDisclosure(state, false);
					button.focus();
				}
			});
		}

		const {button, panel, positions} = state;
		if (narrow.matches) {
			for (const node of Array.from(bar.children)) {
				if (node.matches('.filter-widget:not(.ic-empty-filter), form.product_order') &&
					!node.matches('.product_search, .widget_product_categories, .product_category_filter') &&
					!node.querySelector('.product-search-box, .product-category-filter-container')) {
					const position = document.createComment('Filter widget position');
					node.before(position);
					positions.set(node, position);
				}
			}
			for (const [node, position] of positions) {
				if (node.parentNode === bar) {
					panel.append(node);
				} else if (node.parentNode !== panel) {
					position.remove();
					positions.delete(node);
				}
			}
			button.hidden = positions.size === 0;
		} else {
			const focus = document.activeElement;
			const restoreFocus = panel.contains(focus) || focus === button;
			for (const [node, position] of positions) {
				if (node.parentNode === panel) {
					position.replaceWith(node);
				} else {
					position.remove();
				}
			}
			positions.clear();
			button.hidden = true;
			setDisclosure(state, false);
			if (restoreFocus) {
				const target = focus === button ? bar.querySelector('.product-search-box, select, input:not([type="hidden"])') : focus;
				target?.focus();
			}
		}
		return state;
	}

	function inputNames() {
		const fields = [
			['.product-search-box', labels.search],
			['.product-search-submit', labels.search],
			['select.product_order_selector', labels.sort],
			['input[name="min-price"]', labels.minPrice],
			['input[name="max-price"]', labels.maxPrice],
			['input.ic-current-quantity, form.add-to-shopping-cart input[name="current_quantity"][type="number"]', labels.quantity]
		];
		document.querySelectorAll('.ic-clean-filters, .ic-clean-search, .ic-clean-single, .ic-clean-full').forEach(root => {
			for (const [selector, name] of fields) {
				root.querySelectorAll(selector).forEach(field => {
					if (field.type === 'hidden' || !field.getClientRects().length || getComputedStyle(field).visibility === 'hidden') {
						return;
					}
					const labelledBy = (field.getAttribute('aria-labelledby') || '').trim().split(/\s+/);
					const hasLabel = node => node && (node.textContent.trim() || node.getAttribute('aria-label')?.trim() || node.title?.trim());
					if (field.getAttribute('aria-label')?.trim() || field.title.trim() ||
						labelledBy.some(id => hasLabel(document.getElementById(id))) ||
						Array.from(field.labels || []).some(hasLabel) ||
						(field.type === 'submit' && (field.getAttribute('value')?.trim() || field.textContent.trim()))) {
						return;
					}
					field.setAttribute('aria-label', name);
				});
			}
		});
	}

	function initializeSections(container) {
		const items = Array.from(container.children).flatMap(panel => {
			const heading = panel.querySelector(':scope > h3.catalog-header');
			const nativeLabel = panel.matches('.product-description') ? container.dataset.description :
				panel.matches('.product-features') ? container.dataset.specifications : '';
			const label = nativeLabel || heading?.textContent.trim();
			return label ? [{panel, heading, label}] : [];
		});
		if (!items.length) {
			return;
		}
		tabGroups.add(container);
		const tablist = document.createElement('div');
		tablist.className = 'ic-clean-tabs';
		tablist.setAttribute('role', 'tablist');
		tablist.setAttribute('aria-label', labels.details);
		const groupId = 'ic-clean-tabs-' + ++nextId;

		function select(index, updateHistory) {
			items.forEach(({button, panel}, position) => {
				const selected = index === position;
				button.setAttribute('aria-selected', String(selected));
				button.tabIndex = selected ? 0 : -1;
				panel.hidden = !selected;
			});
			if (updateHistory && location.hash !== items[index].hash) {
				history.pushState(null, '', items[index].hash);
			}
		}

		items.forEach((item, index) => {
			const {panel, heading, label} = item;
			const controlId = groupId + '-' + index;
			item.alias = panel.id;
			item.hash = '#' + encodeURIComponent((item.alias || controlId) + '_tab');
			panel.id = item.alias && document.querySelectorAll('#' + CSS.escape(item.alias)).length === 1 ? item.alias : controlId;
			const button = document.createElement('button');
			item.button = button;
			button.type = 'button';
			button.textContent = label;
			button.id = controlId + '-tab';
			button.setAttribute('role', 'tab');
			button.setAttribute('aria-controls', panel.id);
			panel.setAttribute('role', 'tabpanel');
			panel.setAttribute('aria-labelledby', button.id);
			panel.tabIndex = 0;
			if (heading) {
				heading.hidden = true;
			}
			tablist.append(button);
			button.addEventListener('click', () => select(index, true));
			button.addEventListener('keydown', event => {
				const movement = {
					ArrowRight: (index + 1) % items.length,
					ArrowLeft: (index + items.length - 1) % items.length,
					Home: 0,
					End: items.length - 1
				};
				if (Object.hasOwn(movement, event.key)) {
					event.preventDefault();
					const target = movement[event.key];
					select(target, true);
					items[target].button.focus();
				}
			});
		});

		function restoreFromHash() {
			if (!container.isConnected) {
				window.removeEventListener('hashchange', restoreFromHash);
				window.removeEventListener('popstate', restoreFromHash);
				return;
			}
			const match = items.findIndex(item => location.hash === item.hash ||
				(item.alias && location.hash === '#' + encodeURIComponent(item.alias)));
			select(match < 0 ? 0 : match, false);
		}
		container.prepend(tablist);
		restoreFromHash();
		window.addEventListener('hashchange', restoreFromHash);
		window.addEventListener('popstate', restoreFromHash);
	}

	function refresh() {
		const bars = Array.from(document.querySelectorAll('.ic-clean-filters'));
		const states = bars.map(filterBar);
		if (ajaxCompleted && pendingFocus) {
			const {index, open, selector, active} = pendingFocus;
			const bar = bars[index];
			const state = states[index];
			if (bar && state && narrow.matches && !state.button.hidden && open) {
				setDisclosure(state, true);
			}
			if (bar && state && !active.isConnected && document.activeElement === document.body) {
				(bar.querySelector(selector) || (!state.button.hidden ? state.button : null))?.focus();
			}
			pendingFocus = undefined;
			ajaxCompleted = false;
		}
		document.querySelectorAll('.ic-clean-sections').forEach(container => {
			if (!tabGroups.has(container)) {
				initializeSections(container);
			}
		});
		inputNames();
	}

	function scheduleRefresh() {
		if (!refreshFrame) {
			refreshFrame = requestAnimationFrame(() => {
				refreshFrame = undefined;
				refresh();
			});
		}
	}

	window.jQuery(() => {
		if (window.jQuery.ic) {
			window.jQuery.ic.addAction('ic_self_submit_before', () => {
				const listing = window.ic_product_list?.[0];
				ajaxColumns = listing?.matches('.ic-clean-grid') ?
					Array.from(listing.classList).find(name => /^ic-clean-columns-[1-5]$/.test(name)) : undefined;
				const active = document.activeElement;
				const bar = active?.closest('.ic-clean-filters');
				if (!bar) {
					return;
				}
				const index = Array.from(document.querySelectorAll('.ic-clean-filters')).indexOf(bar);
				const state = filterBars.get(bar);
				const selector = active.matches('.filter-url') ? '[aria-current="page"]' :
					active.name ? '[name="' + CSS.escape(active.name) + '"]:not([type="hidden"])' : '.ic-clean-filter-button';
				pendingFocus = {index, open: state && !state.panel.hidden, selector, active};
			});
			window.jQuery.ic.addAction('ic_self_submit', () => {
				const listing = window.ic_product_list?.[0];
				if (ajaxColumns && listing?.matches('.ic-clean-grid')) {
					for (const name of Array.from(listing.classList)) {
						if (/^ic-clean-columns-[1-5]$/.test(name)) {
							listing.classList.remove(name);
						}
					}
					listing.classList.add(ajaxColumns);
				}
				ajaxColumns = undefined;
				ajaxCompleted = Boolean(pendingFocus);
				scheduleRefresh();
			});
		}

		document.addEventListener('ic-clean-filters-change', scheduleRefresh);
		narrow.addEventListener('change', scheduleRefresh);
		const observer = new MutationObserver(records => {
			if (records.some(record => record.target.closest?.('.ic-clean-filters, .ic-clean-search, .ic-clean-single, .ic-clean-full') ||
				Array.from(record.addedNodes).some(node => node.matches?.('.ic-clean-filters, .ic-clean-single, .ic-clean-full') ||
					node.querySelector?.('.ic-clean-filters, .ic-clean-single, .ic-clean-full')))) {
				scheduleRefresh();
			}
		});
		observer.observe(document.body, {childList: true, subtree: true, attributes: true, attributeFilter: ['class', 'hidden', 'style', 'type']});
		refresh();
	});
})();
