(function (wp, config) {
 'use strict';
 if (!config) { return; }
 const {createElement: el, Fragment, useState, useEffect, useRef} = wp.element;
 const {__, _n, sprintf} = wp.i18n;
 const {Button, Modal, SelectControl, PanelBody, ExternalLink} = wp.components;
 // Extension slots: IcEpcLayoutSource replaces Used by/Reset on non-default layouts; IcEpcLayoutMore sits between Used by and Reset on the default.
 const slots = window.icEpcLayoutSlots = window.icEpcLayoutSlots || {};
 ['IcEpcLayoutSource', 'IcEpcLayoutMore'].forEach(name => { if (!slots[name]) { slots[name] = wp.components.createSlotFill(name); } });
 const brandCopy = config.catalogName ? {
  // translators: %s: catalog plugin name.
  invalidLayout: sprintf(__('The layout must contain one empty Product Description block. Repair the layout or reset to %s default before saving.', 'ecommerce-product-catalog'), config.catalogName),
  // translators: %s: catalog plugin name.
  reset: sprintf(__('Reset to %s default…', 'ecommerce-product-catalog'), config.catalogName),
  // translators: %s: catalog plugin name.
  resetTitle: sprintf(__('Reset to %s default?', 'ecommerce-product-catalog'), config.catalogName),
  // translators: %s: catalog plugin name.
  resetBody: sprintf(__("The default layout is replaced with %s's built-in layout. Every product that uses the default layout changes when you save. Products with their own layout don't change.", 'ecommerce-product-catalog'), config.catalogName),
 } : {
  invalidLayout: __('The layout must contain one empty Product Description block. Repair the layout or reset to EPC default before saving.', 'ecommerce-product-catalog'),
  reset: __('Reset to EPC default…', 'ecommerce-product-catalog'),
  resetTitle: __('Reset to EPC default?', 'ecommerce-product-catalog'),
  resetBody: __("The default layout is replaced with EPC's built-in layout. Every product that uses the default layout changes when you save. Products with their own layout don't change.", 'ecommerce-product-catalog'),
 };
 const isDefault = config.isDefault !== false;
 const SSR = wp.serverSideRender.default || wp.serverSideRender;
 const STORE = 'ic-epc/layout-preview';
 // This store is deliberately separate from every core entity and undo history.
 wp.data.registerStore(STORE, {
  reducer: (state = {products: [], selected: 0}, action) => action.type === 'PRODUCTS' ? {...state, products: action.products, selected: action.products.length ? action.products[0].id : 0} : action.type === 'SELECT' ? {...state, selected: action.id} : state,
  actions: {products: products => ({type: 'PRODUCTS', products}), select: id => ({type: 'SELECT', id})},
  selectors: {getProducts: state => state.products, getSelected: state => state.selected, getProduct: state => state.products.find(product => product.id === state.selected)}
 });
 let resetIntent = null;
 const settingsNotice = changed => { const notices = wp.data.dispatch('core/notices'); if (changed) { notices.createInfoNotice(__('Product page settings changed. Reset to default to apply them.', 'ecommerce-product-catalog'), {id: 'ic-epc-source-settings-changed', isDismissible: false}); } else { notices.removeNotice('ic-epc-source-settings-changed'); } };
 wp.apiFetch.use((options, next) => {
  const path = options.path || options.url || '', method = (options.method || 'GET').toUpperCase();
  if (method !== 'GET' && config.productTypes.some(type => path.includes(type.route + '/'))) {
   return Promise.reject({code: 'ic_epc_layout_read_only', message: __('Product data cannot be edited in the default layout.', 'ecommerce-product-catalog')});
  }
  if (method === 'GET' && path.includes('/wp/v2/block-renderer/')) {
   const route = path.split('?')[0];
   const native = config.cleanCanvas && /\/wp\/v2\/block-renderer\/ic-epc\/(size|weight|sku|mpn)$/.test(route);
   options = {...options, headers: {...options.headers, 'X-IC-EPC-Layout-Source': String(config.id), ...(native ? {'X-IC-EPC-Native-Preview': '1'} : {})}};
  }
  const sourceWrite = method !== 'GET' && path.split('?')[0].endsWith('/wp/v2/ic-epc-layouts/' + config.id);
  if (sourceWrite && resetIntent && options.data?.content === resetIntent.content) { options = {...options, data: {...options.data, content: config.factory, ic_epc_layout_reset: {factory_hash: resetIntent.factory_hash}}}; }
  return next(options).then(result => { if (sourceWrite && result?.ic_epc_layout_source) { resetIntent = null; config.factoryHash = result.ic_epc_layout_source.factory_hash; config.factory = result.ic_epc_layout_source.factory || config.factory; settingsNotice(result.ic_epc_layout_source.settings_changed); } return result; });
 });
 function readProducts(type, page = 1) {
  return wp.apiFetch({path: type.route + '?context=edit&status=publish&per_page=100&orderby=id&order=asc&_fields=id,title,content,type,ic_epc_full_layout_state&page=' + page}).then(products => products.length === 100 ? readProducts(type, page + 1).then(rest => products.concat(rest)) : products).catch(() => []);
 }
 Promise.all(config.productTypes.map(type => readProducts(type).then(products => products.map(product => ({...product, route: type.route})))))
  .then(groups => wp.data.dispatch(STORE).products(groups.flat().sort((a,b) => a.id - b.id)));
 const toolkit = window.icEpcLayeredEditor(config);
 const PANEL = wp.editor.PluginDocumentSettingPanel || wp.editPost.PluginDocumentSettingPanel;
 const BackButtonFill = wp.editPost?.__experimentalMainDashboardButton;
 const FullscreenModeClose = wp.editPost?.__experimentalFullscreenModeClose;
 (config.partRegistry || []).filter(part => (part.id.startsWith('epc/') || part.required_feature) && part.block_name.startsWith('ic-epc/') && part.block_name !== 'ic-epc/description').forEach(part => {
  if (!wp.blocks.getBlockType(part.block_name)) {
   wp.blocks.registerBlockType(part.block_name, {apiVersion: 3, title: part.label, attributes: {requiredFeature: {type: 'string'}, partLabel: {type: 'string'}, ic_context_id: {type: 'number'}}, variations: part.required_feature ? [{name: 'product-tab-part', isDefault: true, attributes: {requiredFeature: part.required_feature, partLabel: part.label}}] : [], category: 'ic-epc-product-page-parts', edit: () => null, save: () => null});
  }
 });
 function Preview({props, part}) {
  const sample = wp.data.useSelect(select => select(STORE).getSelected(), []);
  const blockProps = wp.blockEditor.useBlockProps({className: 'ic-epc-editor-part ic-epc-source-part', 'data-ic-epc-clean-field': toolkit.cleanField(part)});
  const previewRef = useRef(null);
  useEffect(() => config.cleanCanvas ? toolkit.watchCleanCanvas(previewRef.current) : undefined, []);
  useEffect(() => {
   const node = previewRef.current;
   if (!node) { return; }
   // Saved product controls stay inert; the settings placeholder is actionable.
   const update = () => { node.inert = !node.querySelector('.ic-epc-hidden-part'); };
   update();
   const observer = new MutationObserver(update);
   observer.observe(node, {childList: true, subtree: true});
   return () => observer.disconnect();
  }, []);
  const label = props.attributes.partLabel || (part && part.label) || __('Product part', 'ecommerce-product-catalog');
  const owner = props.attributes.extensionName || (part && part.extension_name) || __('its extension', 'ecommerce-product-catalog');
  if (!config.tabs?.unlocked && (props.attributes.requiredFeature || part?.required_feature) === 'custom-product-tabs') { return el('div', blockProps, el('strong', null, label), el(window.icEpcProductTabs.LockNote, {id: 'ic-epc-part-note-' + props.clientId})); }
  if (props.name === 'ic-epc/part' && (!part || !part.available)) {
   return el('div', blockProps, el('span', {className: 'ic-epc-unavailable-label'}, __('Unavailable part', 'ecommerce-product-catalog')), el('div', {className: 'ic-epc-unavailable-part'}, el('strong', null, label), !part && ' — ', !part && sprintf(__('Unavailable because %1$s is not active. It\'s kept in this layout and shows again when %1$s is active.', 'ecommerce-product-catalog'), owner), ' ', el(Button, {variant: 'link', onClick: () => wp.data.dispatch('core/block-editor').removeBlock(props.clientId)}, __('Remove block', 'ecommerce-product-catalog'))));
  }
  return el(wp.element.Fragment, null,
   (part?.id === 'epc/price-table' || part?.replaces?.includes('epc/price-table')) && el(wp.blockEditor.InspectorControls, null, el(wp.components.PanelBody, {title: __('Product Price', 'ecommerce-product-catalog')}, el('p', null, __("Shows each product's own price. Set it in the product editor.", 'ecommerce-product-catalog')))),
   part?.id === 'epc/image-gallery' && el(wp.blockEditor.InspectorControls, null, el(wp.components.PanelBody, {title: __('Product Image', 'ecommerce-product-catalog')}, el('p', null, __("Shows each product's own image. Set it in the product editor.", 'ecommerce-product-catalog')))),
   el('div', blockProps, el('div', {ref: previewRef, inert: '', className: config.cleanCanvas ? 'ic-epc-preview-surface' : undefined}, sample ? el(SSR, {key: sample, block: props.name, attributes: {...props.attributes, ic_context_id: sample}, urlQueryArgs: {post_id: sample}, EmptyResponsePlaceholder: () => el('div', {className: 'ic-epc-empty-part'}, el('strong', null, label), ' — ', __('No value for this product yet. It appears on the page once it\'s filled in.', 'ecommerce-product-catalog'))}) : el('div', {className: 'ic-epc-empty-part'}, label))));
 }
 wp.hooks.addFilter('editor.BlockEdit', 'ic-epc/layout-source-preview', BlockEdit => function (props) {
  const part = config.partRegistry.find(item => props.name === 'ic-epc/part' ? item.id === props.attributes.partId : item.block_name === props.name);
  return props.name !== 'ic-epc/description' && (part || props.name === 'ic-epc/part') ? el(Preview, {props, part}) : el(BlockEdit, props);
 });
 function validTree(raw) {
  try {
   const blocks = wp.blockSerializationDefaultParser.parse(raw), nodes = blocks.filter(block => block.blockName || (block.innerHTML || '').trim());
   if (nodes.length !== 1 || nodes[0].blockName !== 'ic-epc/layout' || nodes[0].attrs.schemaVersion !== 1) { return false; }
   let descriptions = 0, valid = true;
   const context = ['icEpcPreviewProductId','icEpcContext','previewProductId','selectedProduct','ic_context_id','ic_context_post_type','previewProduct','productSearch'];
   const attrsClean = attrs => Object.entries(attrs || {}).every(([key,value]) => !context.includes(key) && (!value || typeof value !== 'object' || attrsClean(value)));
   const walk = list => list.forEach(block => {
    if (!attrsClean(block.attrs)) { valid = false; }
    if (block.blockName === 'ic-epc/description') {
     descriptions++;
     if ((block.innerBlocks || []).length || block.innerHTML || !block.attrs.lock || block.attrs.lock.remove !== true || block.attrs.lock.move) { valid = false; }
    }
    if (block !== nodes[0] && block.blockName === 'ic-epc/layout') { valid = false; }
    walk(block.innerBlocks || []);
   });
   walk(nodes); return valid && descriptions === 1;
  } catch (error) { return false; }
 }
 function Panel() {
  const products = wp.data.useSelect(select => select(STORE).getProducts(), []);
  const selected = wp.data.useSelect(select => select(STORE).getSelected(), []);
  const raw = wp.data.useSelect(select => select('core/editor').getEditedPostContent(), []);
  const {fullscreen, showIconLabels} = wp.data.useSelect(select => {
   const preferences = select('core/preferences');
   return {
    fullscreen: preferences?.get('core/edit-post', 'fullscreenMode'),
    showIconLabels: preferences?.get('core', 'showIconLabels')
   };
  }, []);
  const [reset, setReset] = useState(false), trigger = useRef(null);
  const nativeRegistry = wp.data.useRegistry();
  useEffect(() => {
   if (resetIntent && raw !== resetIntent.content) { resetIntent = null; }
   const dispatch = wp.data.dispatch('core/editor');
   if (!validTree(raw)) {
    dispatch.lockPostSaving('ic-epc-layout-source-invalid'); dispatch.lockPostAutosaving('ic-epc-layout-source-invalid');
    wp.data.dispatch('core/notices').createErrorNotice(brandCopy.invalidLayout, {id: 'ic-epc-layout-source-invalid', isDismissible: false});
   } else {
    dispatch.unlockPostSaving('ic-epc-layout-source-invalid'); dispatch.unlockPostAutosaving('ic-epc-layout-source-invalid');
    wp.data.dispatch('core/notices').removeNotice('ic-epc-layout-source-invalid');
   }
  }, [raw]);
  useEffect(() => {
   if (!isDefault) { return; }
   settingsNotice(config.settingsChanged);
   wp.data.dispatch('core/notices').createInfoNotice(__('Changes here apply to every product that uses the default layout as soon as you save. Products with their own layout don\'t change.', 'ecommerce-product-catalog'), {id: 'ic-epc-layout-source-scope', isDismissible: false});
  }, []);
  const close = () => { setReset(false); setTimeout(() => trigger.current && trigger.current.focus(), 0); };
  return el(Fragment, null,
   fullscreen && config.backUrl && BackButtonFill && FullscreenModeClose &&
    el(BackButtonFill, null, el(FullscreenModeClose, {href: config.backUrl, initialPost: {type: 'ic_epc_layout'}, showTooltip: !showIconLabels})),
   el(PANEL, {name: 'ic-epc-default-layout', title: __('Layout', 'ecommerce-product-catalog'), className: 'ic-epc-source-panel', initialOpen: true},
    el('div', {className: 'ic-epc-source-section'}, el(SelectControl, {label: __('Preview with product', 'ecommerce-product-catalog'), value: selected, options: [{label: __('Choose a product', 'ecommerce-product-catalog'), value: 0}].concat(products.map(product => ({label: wp.htmlEntities.decodeEntities(product.title.raw || product.title.rendered), value: product.id}))), onChange: value => wp.data.dispatch(STORE).select(Number(value))}), el('p', {className: 'ic-epc-source-help'}, __('Only for previewing here. Not saved in the layout.', 'ecommerce-product-catalog'))),
    !isDefault && el(slots.IcEpcLayoutSource.Slot, {fillProps: {layoutId: config.id}}),
    !isDefault && el('div', {className: 'ic-epc-source-actions'}, el(toolkit.NewParts)),
    isDefault && el('div', {className: 'ic-epc-source-section'}, el('h3', null, __('Used by', 'ecommerce-product-catalog')), el('p', null, sprintf(_n('%d product uses this layout.', '%d products use this layout.', config.counts.inherited, 'ecommerce-product-catalog'), config.counts.inherited)), el('p', {className: 'ic-epc-source-help'}, sprintf(_n("%d product has its own layout and won't change.", "%d products have their own layout and won't change.", config.counts.own, 'ecommerce-product-catalog'), config.counts.own))),
    isDefault && el(slots.IcEpcLayoutMore.Slot, {fillProps: {layoutId: config.id}}),
    isDefault && config.promo?.visible && el('div', {className: 'ic-epc-source-section ic-epc-layout-promo'}, el('h3', null, __('More layouts', 'ecommerce-product-catalog')), el('div', {className: 'ic-epc-layout-promo-box'}, el('p', null, __('All products share this one layout. To create more layouts and choose one for each product or category, use Product Page Customizer.', 'ecommerce-product-catalog')), el(ExternalLink, {href: config.promo.url}, __('See Product Page Customizer', 'ecommerce-product-catalog')))),
    isDefault && el('div', {className: 'ic-epc-source-actions'}, el(Button, {variant: 'secondary', onClick: event => { trigger.current = event.currentTarget; setReset(true); }}, brandCopy.reset), el(toolkit.NewParts))),
   // Keep the canvas notice and its dialog alive when the native sidebar closes.
   el(toolkit.NewParts, {pattern: true, noticeOnly: true}),
   el(toolkit.HistoryTracker, {enabled: true}),
   reset && el(Modal, {className: 'ic-epc-layout-dialog', title: brandCopy.resetTitle, onRequestClose: close},
    el('p', null, brandCopy.resetBody),
    el('div', {className: 'ic-epc-layout-dialog-actions'}, el(Button, {variant: 'tertiary', onClick: close}, __('Cancel', 'ecommerce-product-catalog')), el(Button, {variant: 'primary', onClick: () => { nativeRegistry.batch(() => wp.data.dispatch('core/block-editor').resetBlocks(wp.blocks.parse(config.factory))); resetIntent = {factory_hash: config.factoryHash, content: wp.data.select('core/editor').getEditedPostContent()}; close(); }}, __('Reset', 'ecommerce-product-catalog')))));
 }
 wp.plugins.registerPlugin('ic-epc-product-layout', {render: Panel});
})(window.wp, window.icEpcProductLayoutConfig);
