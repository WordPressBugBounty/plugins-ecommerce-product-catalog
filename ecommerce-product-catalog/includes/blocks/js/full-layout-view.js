/* Boxed section behavior belongs to the default Full layout's parts. */
(function ($) {
 'use strict';
 function initializeProductTabs() {
  $('.ic-epc-full-layout .ic-epc-product-tabs').each(function () {
   const container = $(this), configured = container.attr('data-show-as');
   const mode = configured === 'tabs' && !container.is('[data-ic-clean-follow]') && container.closest('#product_page, .al_product').hasClass('responsive') ? 'accordion' : configured;
   if (container.data('icEpcTabsMode') === mode) { return; }
   let items = container.data('icEpcTabsItems');
   if (!items) {
    items = container.children('.ic-epc-tab-panel').toArray().map(node => ({panel: $(node), header: $(node).children('.ic-epc-tab-header')}));
    container.data('icEpcTabsItems', items);
   }
   items.forEach(item => {
    const link = item.header.children('a'); if (link.length) { link.contents().unwrap(); }
    item.header.off('.icEpcTabs').removeClass('active open').removeAttr('role tabindex aria-expanded aria-controls').prependTo(item.panel);
    const body = item.panel.children('.ic_accordion_content_container'); if (body.length) { body.contents().unwrap(); }
    item.panel.prop('hidden', false).prop('inert', false).removeClass('ic_tab_content active').removeAttr('role aria-hidden aria-labelledby');
   });
   container.children('.ic_tabs').remove();
   container.removeClass('ic_tabs_container ic_accordion_container ic-epc-is-accordion').addClass(mode === 'tabs' ? 'ic_tabs_container' : mode === 'accordion' ? 'ic_accordion_container ic-epc-is-accordion' : '');
   const tabs = mode === 'tabs' ? $('<div class="ic_tabs" role="tablist"/>').prependTo(container) : null;
   function open(index, updateHash) {
    items.forEach((item, position) => {
     const active = position === index;
     if (mode === 'sections') { return; }
     if (mode === 'accordion') { item.header.toggleClass('open', active).attr('aria-expanded', String(active)); item.body.prop('hidden', !active).prop('inert', !active); }
     else { item.header.toggleClass('active', active).find('a').attr({'aria-selected': String(active), tabindex: active ? 0 : -1}); item.panel.toggleClass('active', active).prop('hidden', !active).prop('inert', !active).attr('aria-hidden', String(!active)); }
    });
    if (updateHash && items[index]) { history.pushState({}, document.title, '#' + (items[index].panel.attr('data-tab-alias') || items[index].panel.attr('id') + '_tab')); }
   }
   items.forEach((item, index) => {
    const id = item.panel.attr('id');
    item.header.attr('id', id + '-header');
    if (mode === 'accordion') {
     item.body = $('<div class="ic_accordion_content_container"/>').append(item.panel.contents().not(item.header)).appendTo(item.panel);
     item.header.attr({role: 'button', tabindex: 0, 'aria-controls': id + '-body'});
     item.body.attr('id', id + '-body');
     item.header.on('click.icEpcTabs keydown.icEpcTabs', event => {
      if (event.type === 'keydown' && !['Enter',' '].includes(event.key)) { return; }
      event.preventDefault(); const close = item.header.hasClass('open'); open(close ? -1 : index, !close);
      if (close) { history.pushState({}, document.title, location.pathname + location.search); }
     });
    } else if (mode === 'tabs') {
     item.header.appendTo(tabs).wrapInner($('<a/>').attr({href: '#' + (item.panel.attr('data-tab-alias') || id + '_tab'), role: 'tab', id: id + '-link', 'aria-controls': id}));
     item.panel.addClass('ic_tab_content').attr({role: 'tabpanel', 'aria-labelledby': id + '-link'});
     item.header.on('click.icEpcTabs', event => { event.preventDefault(); open(index, true); });
     item.header.find('a').on('keydown.icEpcTabs', event => {
      const target = event.key === 'ArrowRight' ? (index + 1) % items.length : event.key === 'ArrowLeft' ? (index + items.length - 1) % items.length : event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1 : -1;
      if (target >= 0) { event.preventDefault(); open(target, true); items[target].header.find('a').trigger('focus'); }
     });
    }
   });
   function fromHash() {
    const index = items.findIndex(item => '#' + item.panel.attr('id') + '_tab' === location.hash || (item.panel.attr('data-tab-alias') && '#' + item.panel.attr('data-tab-alias') === location.hash));
    open(index < 0 ? 0 : index, false);
    if (mode === 'sections' && index >= 0) { items[index].panel[0].scrollIntoView(); }
   }
   container.find('.ic-epc-section-links a').off('.icEpcTabs').on('click.icEpcTabs', function (event) { event.preventDefault(); history.pushState({}, document.title, $(this).attr('href')); fromHash(); });
   fromHash(); container.data('icEpcTabsMode', mode);
   const old = container.data('icEpcTabsHistory'); if (old) { $(window).off('popstate.icEpcTabs hashchange.icEpcTabs', old); }
   container.data('icEpcTabsHistory', fromHash); $(window).on('popstate.icEpcTabs hashchange.icEpcTabs', fromHash);
  });
 }
 function initialize() {
  initializeProductTabs();
  // Core's editor wrappers have theme-dependent flow rules. The default EPC
  // sections use the legacy product geometry while keeping their saved attrs.
  $('.ic-epc-full-layout .ic-epc-product-details').removeClass('wp-block-columns is-layout-flex wp-block-columns-is-layout-flex');
  $('.ic-epc-full-layout .ic-epc-product-details > .ic-epc-details-column, .ic-epc-full-layout .ic-epc-product-details > .ic-epc-gallery-column').removeClass('wp-block-column is-layout-flow wp-block-column-is-layout-flow');
  $('.ic-epc-full-layout .after-product-details.wp-block-group, .ic-epc-full-layout .after-product-description.wp-block-group').each(function () {
   const section = $(this);
   section.children('.wp-block-group__inner-container').each(function () { $(this).replaceWith($(this).contents()); });
   section.addClass('ic-epc-default-section').removeClass('wp-block-group is-layout-flow wp-block-group-is-layout-flow');
  });
  $('.ic-epc-full-layout .after-product-details.ic-epc-default-section').each(function () {
   const container = $(this), root = container.closest('.boxed');
   if (!root.length) { return; }
   const mobile = root.hasClass('responsive'), mode = mobile ? 'accordion' : 'tabs';
   if (container.data('icEpcPartMode') === mode) { return; }
   let items = container.data('icEpcPartItems');
   if (!items) {
    items = container.children('div').toArray().map(node => ({panel: $(node), header: $(node).children('h3.catalog-header').first()})).filter(item => item.header.length);
    container.data('icEpcPartItems', items);
   }
   if (!items.length) { container.css('display', 'block'); return; }
   items.forEach(item => {
    const link = item.header.children('a'); if (link.length) { link.contents().unwrap(); }
    item.header.off('.icEpcParts').removeClass('active open').removeAttr('role tabindex aria-expanded').prependTo(item.panel);
    const inner = item.panel.children('.ic_accordion_content_container'); if (inner.length) { inner.contents().unwrap(); }
    item.panel.removeClass('ic_tab_content active').css('display', '').removeAttr('role aria-hidden');
   });
   container.children('.ic_tabs').remove();
   container.removeClass('ic_tabs_container ic_accordion_container').addClass(mobile ? 'ic_accordion_container' : 'ic_tabs_container');
   const tabs = mobile ? null : $('<div class="ic_tabs" role="tablist"/>').prependTo(container);
   function open(index, updateHash) {
    items.forEach((item, position) => {
     const active = position === index;
     if (mobile) { item.header.toggleClass('open', active).attr('aria-expanded', String(active)); item.panel.children('.ic_accordion_content_container').toggle(active); }
     else { item.header.toggleClass('active', active).find('a').attr({'aria-selected': String(active), tabindex: active ? 0 : -1}); item.panel.toggleClass('active', active).attr('aria-hidden', String(!active)).toggle(active); }
    });
    if (updateHash && items[index]) { history.pushState({}, document.title, '#' + items[index].panel.attr('id') + '_tab'); }
   }
   items.forEach((item, index) => {
    if (mobile) {
     item.panel.children().not(item.header).wrapAll('<div class="ic_accordion_content_container"/>');
     item.header.attr({role: 'button', tabindex: 0}).on('click.icEpcParts keydown.icEpcParts', function (event) {
      if (event.type === 'keydown' && !['Enter', ' '].includes(event.key)) { return; }
      event.preventDefault(); const close = item.header.hasClass('open'); open(close ? -1 : index, !close);
      if (close) { history.pushState({}, document.title, location.pathname + location.search); }
     });
    } else {
     item.header.appendTo(tabs).wrapInner($('<a/>').attr({href: '#' + item.panel.attr('id') + '_tab', role: 'tab', 'aria-controls': item.panel.attr('id')}));
     item.panel.addClass('ic_tab_content').attr('role', 'tabpanel');
     item.header.on('click.icEpcParts', function (event) { event.preventDefault(); open(index, true); });
     item.header.find('a').on('keydown.icEpcParts', function (event) {
      let target = event.key === 'ArrowRight' ? (index + 1) % items.length : event.key === 'ArrowLeft' ? (index + items.length - 1) % items.length : event.key === 'Home' ? 0 : event.key === 'End' ? items.length - 1 : -1;
      if (target >= 0) { event.preventDefault(); open(target, true); items[target].header.find('a').trigger('focus'); }
     });
    }
   });
   function fromHash() { const selected = items.findIndex(item => '#' + item.panel.attr('id') + '_tab' === location.hash); open(selected < 0 ? 0 : selected, false); }
   fromHash(); container.data('icEpcPartMode', mode);
   const oldPopstate = container.data('icEpcPartPopstate'); if (oldPopstate) { $(window).off('popstate.icEpcParts', oldPopstate); }
   container.data('icEpcPartPopstate', fromHash); $(window).on('popstate.icEpcParts', fromHash);
  });
 }
 $(function () { initialize(); $(window).on('resize.icEpcParts', initialize); });
})(jQuery);
