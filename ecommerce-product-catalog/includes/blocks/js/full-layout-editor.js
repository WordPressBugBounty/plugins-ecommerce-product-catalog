/* Combined native product editor and shared layout toolkit. */
(function (wp) {
 'use strict';
 const tabConfig = window.icEpcFullLayoutConfig || window.icEpcProductLayoutConfig;
 if (tabConfig && window.icEpcProductTabs) { window.icEpcProductTabs.registerFallbacks(tabConfig.editor?.layout || tabConfig.storedLayout); }
 window.icAIEditorAdapters = window.icAIEditorAdapters || {};
 window.icAIEditorAdapters['ic-epc/full-description'] = function (field, value) {
  const select = wp.data.select('core/block-editor');
  const find = blocks => blocks.flatMap(block => (block.name === 'ic-epc/description' ? [block] : find(block.innerBlocks || [])));
  const found = select && typeof select.getBlocks === 'function' ? find(select.getBlocks()) : [];
  if (!select || !document.body.classList.contains('block-editor-page')) { return true; }
  if (!window.icEpcFullLayout) { return true; }
  if (!window.icEpcFullLayout.isVirtual()) {
   const meta = wp.data.select('core/editor').getEditedPostAttribute('meta') || {};
   if (meta[window.icEpcFullLayout.enabledKey]) { return true; }
   const native = /<!--\s*\/?wp:/i.test(value) ? wp.blocks.parse(value) : wp.blocks.rawHandler({HTML: value});
   wp.data.dispatch('core/editor').editPost({content: wp.blocks.serialize(native), blocks: native});
   return true;
  }
  try { window.icEpcFullLayout.validate(wp.data.select('core/editor').getEditedPostContent()); } catch (error) { return true; }
  // Always handle a marked field: an invalid tree must never fall back to #content.
  if (found.length !== 1 || typeof value !== 'string') { return true; }
  const children = /<!--\s*\/?wp:/i.test(value) ? wp.blocks.parse(value) : wp.blocks.rawHandler({HTML: value});
  if (find(children).length) { return true; }
  wp.data.dispatch('core/block-editor').replaceInnerBlocks(found[0].clientId, children, false);
  return true;
 };
})(window.wp);
(function (wp) {
 'use strict';
 // A toolkit only: native product/source UI explicitly mounts it in a later phase.
 window.icEpcLayeredEditor = function (config) {
 const {createElement: el, useState, useEffect, useRef, Fragment} = wp.element;
 const {__, sprintf} = wp.i18n;
 const {Button, Modal, Notice, SelectControl, PanelBody, Spinner} = wp.components;
 const roots = blocks => blocks.flatMap(block => (block.name === 'ic-epc/layout' ? [block] : roots(block.innerBlocks || [])));
 const notice = (message, status, actions, id) => wp.data.dispatch('core/notices').createNotice(status, message, {id, actions, isDismissible: false});
 // Per-layout history is content, saved only by the native Update/Save action.
 const registry = config.partRegistry || [];
 const sessionDismissed = new Set();
 const byId = id => registry.find(part => part.id === id);
 const walkParts = blocks => blocks.flatMap(block => {
  const part = block.name === 'ic-epc/part' ? block.attributes.partId : (registry.find(part => part.block_name === block.name) || {}).id;
  return (part ? [part] : []).concat(walkParts(block.innerBlocks || []));
 });
 const unique = values => [...new Set(values)];
 function layoutHistory(blocks) {
  const root = roots(blocks).length === 1 ? roots(blocks)[0] : null;
  const history = Object.assign({version: 1, seen: [], removed: [], dismissed: []}, root && root.attributes.icEpcPartHistory || {});
  ['seen','removed','dismissed'].forEach(key => { history[key] = Array.isArray(history[key]) ? history[key].filter(id => typeof id === 'string') : []; });
  history.seen = unique(history.seen.concat(walkParts(blocks)));
  return history;
 }
 function historyEdit(value) {
  const blocks = wp.data.select('core/block-editor').getBlocks(), root = roots(blocks).length === 1 ? roots(blocks)[0] : null;
  if (!root) { return; }
  wp.data.dispatch('core/block-editor').updateBlockAttributes(root.clientId, {icEpcPartHistory: Object.assign({}, layoutHistory(blocks), value)});
 }
 function availableParts(blocks) {
  const history = layoutHistory(blocks), present = walkParts(blocks);
  return registry.filter(part => part.available && part.offer && !present.includes(part.id) && !history.removed.includes(part.id) && (part.auto_default || !history.seen.includes(part.id)));
 }
 function HistoryTracker({enabled}) {
  const blocks = wp.data.useSelect(select => select('core/block-editor').getBlocks(), []);
  const postId = wp.data.useSelect(select => select('core/editor').getCurrentPostId(), []);
  const previous = useRef(null);
  useEffect(() => {
   if (!enabled) { previous.current = null; return; }
   if (roots(blocks).length !== 1) { return; }
   const present = unique(walkParts(blocks));
   const historyKey = JSON.stringify(roots(blocks)[0].attributes.icEpcPartHistory || null);
   if (!previous.current || previous.current.postId !== postId) { previous.current = {postId, present, historyKey}; return; }
   const old = previous.current;
   previous.current = {postId, present, historyKey};
   const removed = old.present.filter(id => !present.includes(id)), added = present.filter(id => !old.present.includes(id));
   if (!removed.length && !added.length) { return; }
   // Explicit structural actions and native Undo/Redo restore their coupled
   // history. Do not reinterpret that restored snapshot as a new user removal.
   if (old.historyKey !== historyKey) { return; }
   const history = layoutHistory(blocks);
   const dispatch = wp.data.dispatch('core/block-editor');
   if (dispatch.__unstableMarkNextChangeAsNotPersistent) { dispatch.__unstableMarkNextChangeAsNotPersistent(); }
   historyEdit({seen: unique(history.seen.concat(removed, added)), removed: unique(history.removed.concat(removed))});
  }, [enabled, blocks, postId]);
  return null;
 }
 function insertionPoint(blocks, slot, anchor = '', part = null) {
  const flatten = (nodes, root = undefined) => nodes.flatMap((block, index) => [{block, index, root}].concat(flatten(block.innerBlocks || [], block.clientId)));
  const nodes = flatten(blocks), target = nodes.find(node => node.block.name === 'ic-epc/part-slot' && node.block.attributes.slot === slot);
  if (anchor === 'classic' && part) {
   for (const direction of ['before', 'after']) {
    for (const id of part.classic_position?.[direction] || []) {
     const owner = (config.partRegistry || []).find(item => item.id === id);
     const node = nodes.find(item => item.block.name === 'ic-epc/part' ? item.block.attributes.partId === id : item.block.name === owner?.block_name);
     if (node) { return {index: node.index + (direction === 'after' ? 1 : 0), root: node.root}; }
    }
   }
   const detail = nodes.find(node => node.block.name === 'core/column' && /(?:^|\s)ic-epc-details-column(?:\s|$)/.test(node.block.attributes.className || ''));
   const end = nodes.find(node => node.block.attributes.className === 'after-product-description');
   if (part.classic_hook === 'product_details' && detail) { return {index: detail.block.innerBlocks.length, root: detail.block.clientId}; }
   if (part.classic_hook === 'single_product_end' && end) { return {index: end.block.innerBlocks.length, root: end.block.clientId}; }
   const layout = nodes.find(node => node.block.name === 'ic-epc/layout');
   if (layout) {
    let index = layout.block.innerBlocks.length;
    layout.block.innerBlocks.some((block, i) => {
     if (block.attributes.className === 'ic-epc-product-details' && ['before_product_details','product_details_container_end','ic_product_admin_actions'].includes(part.classic_hook)) { index = i + (part.classic_hook === 'before_product_details' ? 0 : 1); }
     if (part.classic_hook === 'ic_product_admin_actions' && block.attributes.partId === 'epc/extension-details-container-end') { index = i + 1; }
     if (['after_product_details','after_after_product_details'].includes(part.classic_hook) && block.attributes.className === 'after-product-description') { index = i; return true; }
     return false;
    });
    return {index, root: layout.block.clientId};
   }
  }
  if (target && anchor !== 'after-data') {
   const priceIndex = target.block.innerBlocks.findIndex(block => block.name === 'ic-price-field/ic-price-table' || block.attributes.partId === 'epc/price-table');
   return {index: anchor === 'before-price' && priceIndex >= 0 ? priceIndex : anchor === 'after-price' ? 0 : target.block.innerBlocks.length, root: target.block.clientId};
  }
  if (anchor) {
   const details = nodes.find(node => node.block.name === 'core/column' && /(?:^|\s)ic-epc-details-column(?:\s|$)/.test(node.block.attributes.className || ''));
   if (details) {
    let start = 0, afterData = 0, priceIndex = -1, variationIndex = -1;
    details.block.innerBlocks.forEach((block, i) => {
     const id = block.attributes.partId || block.name.replace('ic-epc/', 'epc/'), slot = block.attributes.slot;
     if (['epc/name','epc/short-description'].includes(id)) { start = i + 1; }
     if (block.name === 'ic-price-field/ic-price-table' || id === 'epc/price-table' || slot === 'price-area') { priceIndex = i; }
     if (id === 'epc/variations') { variationIndex = i; }
     if (['epc/name','epc/short-description','epc/variations','epc/quote-action','epc/price-table','epc/sku','epc/mpn','epc/shipping','epc/size','epc/weight'].includes(id) || block.name === 'ic-price-field/ic-price-table' || ['price-area','after-price'].includes(slot)) { afterData = i + 1; }
    });
    return {index: anchor === 'after-data' ? afterData : priceIndex >= 0 ? priceIndex + (anchor === 'after-price' ? 1 : 0) : anchor === 'after-price' && variationIndex >= 0 ? variationIndex + 1 : start, root: details.block.clientId};
   }
   const price = nodes.find(node => node.block.name === 'ic-price-field/ic-price-table');
   const short = nodes.find(node => node.block.name === 'ic-epc/short-description');
   if (price || short) { const node = price || short; return {index: node.index + (anchor === 'before-price' ? 0 : 1), root: node.root}; }
  }
  if (slot === 'product-tabs') {
   const tabs = nodes.find(node => node.block.name === 'ic-epc/tabs');
   if (tabs) { return {index: tabs.block.innerBlocks.length, root: tabs.block.clientId}; }
   const description = nodes.find(node => node.block.name === 'ic-epc/description');
   const layout = nodes.find(node => node.block.name === 'ic-epc/layout');
   let anchor = description;
   while (anchor?.root && anchor.root !== layout?.block.clientId) { anchor = nodes.find(node => node.block.clientId === anchor.root); }
   return {index: anchor ? anchor.index + 1 : layout?.block.innerBlocks.length || 0, root: layout?.block.clientId, createTabs: true};
  }
  const price = nodes.find(node => node.block.name === 'ic-price-field/ic-price-table');
  if (price) { return {index: price.index + 1, root: price.root}; }
  const details = nodes.find(node => node.block.name === 'core/column' && /(?:^|\s)ic-epc-details-column(?:\s|$)/.test(node.block.attributes.className || ''));
  if (details) {
   const firstData = details.block.innerBlocks.findIndex(block => !['ic-epc/name','ic-epc/short-description','ic-epc/part-slot'].includes(block.name));
   return {index: firstData < 0 ? details.block.innerBlocks.length : firstData, root: details.block.clientId};
  }
  let description = nodes.find(node => node.block.name === 'ic-epc/description');
  const layout = nodes.find(node => node.block.name === 'ic-epc/layout');
  if (anchor) { while (description?.root && description.root !== layout?.block.clientId) { description = nodes.find(node => node.block.clientId === description.root); } }
  return {index: description ? description.index : layout?.block.innerBlocks.length || blocks.length, root: description?.root || layout?.block.clientId};
 }
 function addParts(partsToAdd, registry) {
  registry.batch(() => {
  partsToAdd.forEach(part => {
   const point = insertionPoint(wp.data.select('core/block-editor').getBlocks(), part.slot, part.default_anchor, part);
   let block = wp.blocks.createBlock('ic-epc/part', {partId: part.id, partLabel: part.label, extensionName: part.extension_name, blockName: part.block_name, partAttributes: {}, ...(part.required_feature ? {requiredFeature: part.required_feature} : {})});
   if (part.slot === 'product-tabs') { block = wp.blocks.createBlock('ic-epc/tab', {title: part.tab_title || part.label, tabId: window.icEpcProductTabs.newId()}, [block]); if (point.createTabs) { block = wp.blocks.createBlock('ic-epc/tabs', {}, [block]); } }
   wp.data.dispatch('core/block-editor').insertBlocks(block, point.index, point.root, false);
  });
  const blocks = wp.data.select('core/block-editor').getBlocks();
  historyEdit({seen: unique(layoutHistory(blocks).seen.concat(partsToAdd.map(part => part.id))), removed: layoutHistory(blocks).removed.filter(id => !partsToAdd.some(part => part.id === id))});
  });
 }
 function NewParts({pattern = false, inherited = false, noticeOnly = false}) {
  const nativeRegistry = wp.data.useRegistry();
  const blocks = wp.data.useSelect(select => select('core/block-editor').getBlocks(), []);
  const candidates = roots(blocks).length === 1 ? availableParts(blocks) : [], candidateKey = candidates.map(part => part.id).join('|');
  const [dialog, showDialog] = useState(false), [checked, setChecked] = useState([]);
  const trigger = useRef(null), [hidden, setHidden] = useState(() => candidates.length > 0 && candidates.every(part => sessionDismissed.has(part.id)));
  const open = event => { trigger.current = event && event.currentTarget || document.activeElement; setChecked(candidates.map(part => part.id)); showDialog(true); };
  const close = () => { showDialog(false); setTimeout(() => { if (trigger.current && trigger.current.isConnected) { trigger.current.focus(); } }, 0); };
  const dismissed = layoutHistory(blocks).dismissed;
  useEffect(() => {
   if (!pattern) { return; }
   if (hidden || !candidates.some(part => !dismissed.includes(part.id))) { wp.data.dispatch('core/notices').removeNotice('ic-epc-new-parts'); return; }
   const names = unique(candidates.map(part => part.extension_name));
   const owners = new Intl.ListFormat(document.documentElement.lang || 'en', {style: 'long', type: 'conjunction'}).format(names);
   notice(sprintf(__('New product parts are available from %s.', 'ecommerce-product-catalog'), owners) + ' ' + __('Add them to the default layout to use them for products that use it.', 'ecommerce-product-catalog'), 'info', [
    {label: __('Add newly available parts…', 'ecommerce-product-catalog'), variant: 'primary', onClick: open},
    {label: __('Not now', 'ecommerce-product-catalog'), variant: 'tertiary', noDefaultClasses: true, onClick: () => { candidates.forEach(part => sessionDismissed.add(part.id)); if (!inherited) { historyEdit({dismissed: unique(dismissed.concat(candidates.map(part => part.id)))}); } setHidden(true); wp.data.dispatch('core/notices').removeNotice('ic-epc-new-parts'); }}
   ], 'ic-epc-new-parts');
   return () => wp.data.dispatch('core/notices').removeNotice('ic-epc-new-parts');
  }, [pattern, candidateKey, hidden, dismissed.join('|')]);
  if (!candidates.length) { return null; }
  return el(Fragment, null,
   !noticeOnly && el(Button, {variant: 'secondary', className: 'ic-epc-new-parts-button', onClick: open}, __('Add newly available parts…', 'ecommerce-product-catalog'), el('span', {className: 'ic-epc-part-count'}, candidates.length)),
   dialog && el(Modal, {className: 'ic-epc-layout-dialog ic-epc-parts-dialog', title: __('Add newly available parts', 'ecommerce-product-catalog'), onRequestClose: close},
    el('p', null, __('These parts are available from active extensions and aren\'t in this layout yet:', 'ecommerce-product-catalog')),
    candidates.map(part => el(wp.components.CheckboxControl, {key: part.id, checked: checked.includes(part.id), label: el(Fragment, null, el('strong', null, part.label), el('span', {className: 'ic-epc-part-placement'}, ' — ' + part.extension_name + ' · ' + part.placement)), onChange: value => setChecked(value ? unique(checked.concat(part.id)) : checked.filter(id => id !== part.id))})),
    inherited && el('p', {className: 'ic-epc-parts-help'}, __('Adding parts gives this product its own layout. To add them for all products, edit the default layout.', 'ecommerce-product-catalog')),
    !inherited && el('p', {className: 'ic-epc-parts-help'}, __('Parts you removed from this layout aren\'t listed. You can still add them from the block inserter.', 'ecommerce-product-catalog')),
    el('div', {className: 'ic-epc-layout-dialog-actions'}, el(Button, {variant: 'tertiary', onClick: close}, __('Cancel', 'ecommerce-product-catalog')), el(Button, {variant: 'primary', disabled: !checked.length, onClick: () => { addParts(candidates.filter(part => checked.includes(part.id)), nativeRegistry); close(); }}, __('Add parts', 'ecommerce-product-catalog')))));
 }

 const cleanFields = {size: 'weight', weight: 'size', sku: 'mpn', mpn: 'sku'};
 const cleanCanvases = new WeakMap();
 const cleanSlotFlow = '[data-ic-epc-slot-flow="transparent"]';
 function syncCleanFieldGroups(canvas) {
  const parents = new Set();
  canvas.querySelectorAll('[data-ic-epc-clean-field]').forEach(block => {
   let parent = block.parentElement;
   while (parent?.matches(cleanSlotFlow)) { parent = parent.parentElement; }
   if (parent) { parents.add(parent); }
  });
  canvas.querySelectorAll('[data-ic-epc-clean-flow]').forEach(parent => {
   if (!parents.has(parent)) { parent.removeAttribute('data-ic-epc-clean-flow'); }
  });
  function* authoredChildren(parent) {
   for (const child of parent.children) {
    if (child.matches(cleanSlotFlow)) {
     yield* authoredChildren(child);
    } else {
     yield child;
    }
   }
  }
  for (const parent of parents) {
   parent.setAttribute('data-ic-epc-clean-flow', '');
   let previous = '';
   for (const block of authoredChildren(parent)) {
    const field = block.dataset.icEpcCleanField;
    const table = field && block.querySelector(':scope > .ic-epc-preview-surface .' + field + '-table');
    if (table) {
     const paired = cleanFields[previous] === field;
     block.dataset.icEpcCleanGroup = paired ? 'second' : 'first';
     previous = paired ? '' : field;
    } else {
     block.removeAttribute('data-ic-epc-clean-group');
     if (block.getClientRects().length && block.ownerDocument.defaultView.getComputedStyle(block).visibility !== 'hidden') { previous = ''; }
    }
   }
  }
 }
 function watchCleanCanvas(surface) {
  const canvas = surface?.closest('.ic-epc-clean-native-canvas');
  if (!canvas) { return; }
  let watch = cleanCanvases.get(canvas);
  if (!watch) {
   const observer = new MutationObserver(() => syncCleanFieldGroups(canvas));
   observer.observe(canvas, {subtree: true, childList: true, attributes: true, attributeFilter: ['class', 'hidden', 'style', 'data-ic-epc-slot-flow']});
   watch = {observer, surfaces: 0};
   cleanCanvases.set(canvas, watch);
   syncCleanFieldGroups(canvas);
  }
  watch.surfaces++;
  return () => {
   if (!--watch.surfaces) {
    watch.observer.disconnect();
    cleanCanvases.delete(canvas);
   }
  };
 }
 function cleanField(part) {
  const field = part?.id?.startsWith('epc/') ? part.id.slice(4) : '';
  return config.cleanCanvas && !!cleanFields[field] ? field : undefined;
 }
 return {layoutHistory, historyEdit, availableParts, HistoryTracker, insertionPoint, addParts, NewParts, cleanField, watchCleanCanvas};
 };
})(window.wp);
(function (wp, config, api) {
 'use strict';
 if (!config || !api) { return; }
 const {createElement: el, Fragment, useState, useEffect, useRef} = wp.element;
 const {__, sprintf} = wp.i18n, {Button, Modal, Notice, ExternalLink, Spinner} = wp.components;
 const SSR = wp.serverSideRender.default || wp.serverSideRender;
 // The PHP-only built-in dynamic parts also need client definitions before the
 // combined canvas is parsed. Native bootstrapped server schemas supply their
 // attributes/supports; do not replace any existing widget/extension editor.
 (config.partRegistry || []).filter(part => part.block_name.startsWith('ic-epc/') && part.block_name !== 'ic-epc/description').forEach(part => {
  if (wp.blocks.getBlockType(part.block_name)) { return; }
  wp.blocks.registerBlockType(part.block_name, {
   apiVersion: 3, title: part.label, attributes: {requiredFeature: {type: 'string'}, partLabel: {type: 'string'}, ic_context_id: {type: 'number'}}, variations: part.required_feature ? [{name: 'product-tab-part', isDefault: true, attributes: {requiredFeature: part.required_feature, partLabel: part.label}}] : [], category: 'ic-epc-product-page-parts',
   edit: props => el(SSR, {block: part.block_name, attributes: props.attributes, urlQueryArgs: {post_id: config.id}}),
   save: () => null
  });
 });
 const PANEL = wp.editor.PluginDocumentSettingPanel || wp.editPost.PluginDocumentSettingPanel;
 const toolkit = window.icEpcLayeredEditor(config), STORE = 'ic-epc/full-layout';
 wp.data.registerStore(STORE, {
  reducer: (state = {request: api.getStatus(), dismissed: config.dismissed}, action) => action.type === 'REQUEST' ? Object.assign({}, state, {request: action.value}) : action.type === 'DISMISS' ? Object.assign({}, state, {dismissed: true}) : state,
  actions: {request: value => ({type: 'REQUEST', value}), dismiss: () => ({type: 'DISMISS'})},
  selectors: {getRequest: state => state.request, isDismissed: state => state.dismissed}
 });
 api.subscribe(value => wp.data.dispatch(STORE).request(value));
 function edited() { return wp.data.select('core/editor'); }
 const imageMedia = new Map();
 if (config.legacyImage?.image) { imageMedia.set(Number(config.legacyImage.image.id), config.legacyImage.image); }
 function rememberImage(media) {
  if (!media?.id) { return; }
  imageMedia.set(Number(media.id), {...media, source_url: media.source_url || media.url, alt_text: media.alt_text || media.alt || ''});
 }
 function setProductImage(value) {
  value = Math.max(0, Number(value) || 0);
  if (Number(edited().getEditedPostAttribute('featured_media') || 0) === value) { return; }
  const dispatch = wp.data.dispatch('core/editor');
  const history = wp.data.dispatch('core');
  if (history.__unstableCreateUndoLevel) { history.__unstableCreateUndoLevel(); }
  dispatch.editPost({featured_media: value});
  if (history.__unstableCreateUndoLevel) { history.__unstableCreateUndoLevel(); }
 }
 function installLegacyImageBridge() {
  if (!config.legacyImage) { return; }
  const descriptor = config.legacyImage, owned = new Map();
  let original, featured, projecting = false, focusTarget = null;
  const active = () => edited()?.getCurrentPostId() === config.id && Number(wp.media?.view?.settings?.post?.id) === config.id && api.isVirtual();
  const focus = () => setTimeout(() => {
   const target = focusTarget;
   if (!target) { return; }
   (target.node.isConnected ? target.node : target.wrapper.querySelector('#' + target.id) || target.wrapper.querySelector('#set-post-thumbnail'))?.focus();
  }, 0);
  const wrapped = function (value) {
   if (!active()) { return original.apply(this, arguments); }
   if (Number(value) > 0) { rememberImage(wp.media.attachment(Number(value))?.toJSON()); }
   setProductImage(value); sync(); focus();
  };
  const restore = () => {
   if (featured?.set === wrapped) { featured.set = original; }
   owned.forEach((value, wrapper) => { if (wrapper.isConnected) { wrapper.innerHTML = value.html; } });
   owned.clear();
  };
  function sync() {
   if (projecting) { return; }
   projecting = true;
   try {
    if (!active()) { restore(); return; }
    featured = wp.media.featuredImage;
    if (featured.set !== wrapped) { original = featured.set; featured.set = wrapped; }
    const image = Number(edited().getEditedPostAttribute('featured_media') || 0);
    wp.media.view.settings.post.featuredImageId = image || -1;
    let media = imageMedia.get(image);
    if (image && !media?.source_url) {
     const model = wp.media.attachment(image)?.toJSON();
     if (model?.url) { rememberImage(model); }
     else { const entity = wp.data.select('core').getMedia(image); if (entity?.source_url) { rememberImage(entity); } }
     media = imageMedia.get(image);
    }
    const url = media?.sizes?.medium?.url || media?.media_details?.sizes?.medium?.source_url || media?.source_url;
    const key = image + ':' + (url || '');
    document.querySelectorAll('#postimagediv [data-ic-epc-native-thumbnail]').forEach(wrapper => {
     if (!owned.has(wrapper)) { owned.set(wrapper, {html: wrapper.innerHTML, key: null}); }
     const state = owned.get(wrapper);
     if (state.key === key) { const input = wrapper.querySelector('#_thumbnail_id'); if (input) { input.value = image || '-1'; } return; }
     state.key = key;
     const control = document.createElement('a'); control.href = descriptor.href; control.id = 'set-post-thumbnail'; control.className = 'thickbox'; control.setAttribute('role', 'button'); control.setAttribute('aria-haspopup', 'dialog'); control.setAttribute('aria-controls', 'wp-media-modal');
     const paragraph = document.createElement('p'); paragraph.className = 'hide-if-no-js'; paragraph.append(control);
     const nodes = [paragraph];
     if (image && url) {
      control.setAttribute('aria-describedby', 'set-post-thumbnail-desc');
      const img = document.createElement('img'); img.src = url; img.alt = media.alt_text || ''; img.style.maxWidth = '100%'; img.style.height = 'auto'; control.append(img);
      const description = document.createElement('p'); description.id = 'set-post-thumbnail-desc'; description.className = 'hide-if-no-js howto'; description.textContent = descriptor.description; nodes.push(description);
     } else { control.textContent = descriptor.set_label; }
     if (image) {
      const remove = document.createElement('a'); remove.href = '#'; remove.id = 'remove-post-thumbnail'; remove.setAttribute('role', 'button'); remove.textContent = descriptor.remove_label;
      const paragraph = document.createElement('p'); paragraph.className = 'hide-if-no-js'; paragraph.append(remove); nodes.push(paragraph);
     }
     const input = document.createElement('input'); input.type = 'hidden'; input.id = '_thumbnail_id'; input.name = '_thumbnail_id'; input.value = image || '-1'; nodes.push(input);
     const focused = wrapper.contains(document.activeElement) ? document.activeElement.id : null;
     wrapper.replaceChildren(...nodes);
     if (focused && !document.querySelector('.media-modal')) { wrapper.querySelector('#' + focused)?.focus(); }
    });
   } finally { projecting = false; }
  }
  const clicked = event => {
   const node = event.target.closest?.('#set-post-thumbnail, #remove-post-thumbnail');
   const wrapper = node?.closest('[data-ic-epc-native-thumbnail]');
   if (!wrapper || !active()) { return; }
   focusTarget = {node, id: node.id, wrapper};
   if (node.id === 'set-post-thumbnail') { wp.media.featuredImage.frame().once('close', focus); }
  };
  document.addEventListener('click', clicked, true);
  const observer = new MutationObserver(sync); observer.observe(document.body, {subtree: true, childList: true});
  const unsubscribe = wp.data.subscribe(sync); sync();
  window.addEventListener('pagehide', () => { unsubscribe(); observer.disconnect(); document.removeEventListener('click', clicked, true); restore(); }, {once: true});
 }
 installLegacyImageBridge();

 // A granted descriptor identifies a control; its adapter code stays on this page.
 const fieldDescriptors = config.state.inline_data?.fields || {};
 const providerDescriptors = config.state.inline_data?.providers || {};
 Object.entries(providerDescriptors).forEach(([name, descriptor]) => { fieldDescriptors['provider:' + name] = {property: 'ic_epc_inline_providers.' + name, box_controls: {selector: Object.entries(descriptor.controls).map(([field, control]) => '[name="' + field + (control.array ? '[]' : '') + '"]').join(',')}}; });
 const equalValue = (a, b) => JSON.stringify(a) === JSON.stringify(b);
 const providerBase = name => api.getBaseline().editor.providers?.[name] || providerDescriptors[name];
 const boxAdapters = new Map();
 const textValue = value => String(value && typeof value === 'object' ? value.raw ?? '' : value ?? '');
 function fieldValue(id) {
  const property = fieldDescriptors[id]?.property;
  if (property?.startsWith('ic_epc_inline_providers.')) { const name = property.slice('ic_epc_inline_providers.'.length); return edited().getEditedPostAttribute('ic_epc_inline_providers')?.[name] || {changes: {}, expected: providerBase(name)?.expected || {}}; }
  return textValue(property?.startsWith('meta.') ? (edited().getEditedPostAttribute('meta') || {})[property.slice(5)] : edited().getEditedPostAttribute(property));
 }
 function setField(id, value) {
  const property = fieldDescriptors[id]?.property;
  if (edited().getCurrentPostId() !== config.id || !property || equalValue(fieldValue(id), value)) { return; }
  if (property.startsWith('ic_epc_inline_providers.')) { const name = property.slice('ic_epc_inline_providers.'.length); wp.data.dispatch('core/editor').editPost({ic_epc_inline_providers: {...edited().getEditedPostAttribute('ic_epc_inline_providers'), [name]: value}}); return; }
  wp.data.dispatch('core/editor').editPost(property.startsWith('meta.') ? {meta: {...edited().getEditedPostAttribute('meta'), [property.slice(5)]: value}} : {[property]: value});
 }
 api.registerBoxAdapter = (id, adapter) => {
  if (!fieldDescriptors[id]?.box_controls || boxAdapters.has(id) || !adapter || !['read','write','flush'].every(key => typeof adapter[key] === 'function')) { return false; }
  boxAdapters.set(id, adapter); return true;
 };
 api.ownsInlineControl = name => edited().getCurrentPostId() === config.id && api.isVirtual() && Object.values(fieldDescriptors).some(descriptor => descriptor.box_controls?.name === name);
 api.getProviderValues = name => ({...providerBase(name)?.values, ...fieldValue('provider:' + name).changes});
 api.setProviderValues = (name, values) => {
  const base = providerBase(name); if (!base) { return; }
  const changes = {}; Object.keys(base.values).forEach(field => { if (Object.prototype.hasOwnProperty.call(values, field) && !equalValue(values[field], base.values[field])) { changes[field] = values[field]; } });
  setField('provider:' + name, {changes, expected: base.expected});
 };
 api.registerProviderBoxAdapter = (name, adapter) => api.registerBoxAdapter('provider:' + name, {read: () => { const base = providerBase(name), values = adapter.read(), changes = {}; Object.keys(base.values).forEach(field => { if (Object.prototype.hasOwnProperty.call(values, field) && !equalValue(values[field], base.values[field])) { changes[field] = values[field]; } }); return {changes, expected: base.expected}; }, flush: () => api.setProviderValues(name, adapter.read()), write: intent => adapter.write({...providerBase(name).values, ...intent.changes})});
 const priceContextAdapters = new Map();
 api.registerPriceContextAdapter = (id, callback) => { if (!providerDescriptors[id] || priceContextAdapters.has(id) || typeof callback !== 'function') { return false; } priceContextAdapters.set(id, callback); return true; };
 api.getPriceContext = () => { let context = api.getBaseline().editor.price_context || config.state.inline_data.price_context; priceContextAdapters.forEach(callback => { context = callback(context, {value: fieldValue('price')}); }); return context; };
 api.revealBox = (boxId, selector, sectionSelector = '') => {
  const box = document.getElementById(boxId); if (!box) { return; }
  const panel = 'meta-box-' + box.id, editor = wp.data.select('core/editor');
  if (editor?.isEditorPanelEnabled && !editor.isEditorPanelEnabled(panel)) { wp.data.dispatch('core/editor').toggleEditorPanelEnabled?.(panel); }
  if (box.closest('.metabox-location-side, .edit-post-meta-boxes-area.is-side')) {
   // Side metaboxes live in the document inspector, which Block selection hides.
   wp.data.dispatch('core/interface')?.enableComplementaryArea?.('core', 'edit-post/document');
  } else {
   // The mobile inspector overlays main metaboxes even after they gain focus.
   wp.data.dispatch('core/interface')?.disableComplementaryArea?.('core');
   wp.data.dispatch('core/preferences')?.set?.('core/edit-post', 'metaBoxesMainIsOpen', true);
  }
  box.classList.remove('closed'); box.querySelector('.handlediv')?.setAttribute('aria-expanded', 'true'); box.querySelector('.inside')?.removeAttribute('hidden');
  const focusSection = attempt => {
   const section = sectionSelector ? box.querySelector(sectionSelector) || box : box;
   const controls = Array.from(section.querySelectorAll(selector || 'input,textarea,select,button'));
   const field = controls.find(node => { const rect = node.getBoundingClientRect(); return !node.disabled && node.type !== 'hidden' && rect.width > 0 && rect.height > 0 && getComputedStyle(node).visibility !== 'hidden'; });
   // Core's inspector/panel visibility updates commit after the store actions.
   if (!field && attempt < 20) { setTimeout(() => focusSection(attempt + 1), 50); return; }
   if (!field) { return; }
   section.scrollIntoView({block: 'center'}); section.classList.add('ic-epc-box-section-highlight');
   field.focus({preventScroll: true}); setTimeout(() => section.classList.remove('ic-epc-box-section-highlight'), 1800);
  };
  setTimeout(() => focusSection(0), 0);
 };

 let projectingBoxes = false, suppressedExcerpt = false;
 const composing = new Set(), controlNames = new WeakMap();
 const fieldControls = id => Array.from(document.querySelectorAll(fieldDescriptors[id]?.box_controls?.selector || '[data-ic-epc-no-control]'));
 const hasShortPart = blocks => blocks.some(block => block.name === 'ic-epc/short-description' || (block.name === 'ic-epc/part' && block.attributes?.partId === 'epc/short-description') || hasShortPart(block.innerBlocks || []));
 function syncExcerptBox(active) {
  const suppressed = active && hasShortPart(wp.data.select('core/block-editor').getBlocks());
  const wrapper = document.querySelector('[data-ic-epc-excerpt-controls]'), message = document.querySelector('[data-ic-epc-excerpt-message]');
  if (wrapper) { wrapper.hidden = suppressed; }
  if (message) { message.hidden = !suppressed; }
  if (wrapper) { wrapper.querySelectorAll('input,textarea,select,button').forEach(node => {
   if (suppressed) {
    if (!controlNames.has(node)) { controlNames.set(node, {name: node.getAttribute('name'), disabled: node.disabled}); }
    node.disabled = true; node.removeAttribute('name');
   } else if (controlNames.has(node)) {
    const saved = controlNames.get(node); node.disabled = saved.disabled;
    if (saved.name !== null) { node.setAttribute('name', saved.name); } controlNames.delete(node);
   }
  }); }
  suppressedExcerpt = suppressed;
 }
 ['excerpt','sku','mpn','price','size_length','size_width','size_height','weight'].forEach(id => {
  if (!fieldDescriptors[id]?.box_controls) { return; }
  const read = () => {
   if (id === 'excerpt') {
    if (suppressedExcerpt) { return fieldValue(id); }
    const tiny = window.tinymce?.get('excerpt');
    if (tiny && !tiny.isHidden()) { return tiny.getContent(); }
   }
   return fieldControls(id)[0]?.value ?? fieldValue(id);
  };
  api.registerBoxAdapter(id, {read, flush: () => setField(id, read()), write: value => {
   fieldControls(id).forEach(node => { if (node.value !== value && !composing.has(id)) {
    const focused = document.activeElement === node, start = node.selectionStart, end = node.selectionEnd;
    node.value = value;
    if (focused && start !== null) { node.setSelectionRange(Math.min(start, value.length), Math.min(end, value.length)); }
   } });
   const tiny = id === 'excerpt' ? window.tinymce?.get('excerpt') : null;
   if (tiny && !tiny.isHidden() && tiny.getContent() !== value && !tiny.hasFocus()) { tiny.setContent(value); }
  }});
 });
 api.flushBoxAdapters = () => {
  if (edited().getCurrentPostId() !== config.id || !api.isVirtual()) { return {}; }
  const before = Object.fromEntries([...boxAdapters.keys()].map(id => [id, fieldValue(id)]));
  boxAdapters.forEach(adapter => adapter.flush()); syncExcerptBox(true);
  const patch = {};
  boxAdapters.forEach((adapter, id) => { if (!equalValue(before[id], fieldValue(id))) {
   const property = fieldDescriptors[id].property;
   if (property.startsWith('ic_epc_inline_providers.')) { patch.ic_epc_inline_providers = edited().getEditedPostAttribute('ic_epc_inline_providers'); } else if (property.startsWith('meta.')) { patch.meta = {...patch.meta, [property.slice(5)]: fieldValue(id)}; } else { patch[property] = fieldValue(id); }
  } });
  return patch;
 };
 const onBoxInput = event => {
  if (projectingBoxes || edited().getCurrentPostId() !== config.id || !api.isVirtual()) { return; }
  boxAdapters.forEach((adapter, id) => {
   if (!fieldControls(id).includes(event.target) || id === 'excerpt' && suppressedExcerpt) { return; }
   if (event.type === 'compositionstart') { composing.add(id); return; }
   if (event.type === 'compositionend') { composing.delete(id); }
   if (!composing.has(id)) { setField(id, adapter.read()); }
  });
 };
 ['input','change','compositionstart','compositionend'].forEach(type => document.addEventListener(type, onBoxInput, true));
 let hookedTiny = null;
 function syncBoxes() {
  if (projectingBoxes) { return; }
  projectingBoxes = true;
  try {
   const active = edited().getCurrentPostId() === config.id && api.isVirtual();
   syncExcerptBox(active);
   if (active) { boxAdapters.forEach((adapter, id) => adapter.write(fieldValue(id))); }
   const tiny = window.tinymce?.get('excerpt');
   if (tiny && tiny !== hookedTiny) { hookedTiny = tiny; tiny.on('input change undo redo', () => { if (api.isVirtual() && !suppressedExcerpt && !projectingBoxes) { setField('excerpt', tiny.getContent()); } }); }
  } finally { projectingBoxes = false; }
 }
 wp.data.subscribe(syncBoxes);
 const boxObserver = new MutationObserver(syncBoxes); boxObserver.observe(document.body, {subtree: true, childList: true});
 document.addEventListener('formdata', event => { if (api.isVirtual()) {
  api.flushBoxAdapters(); if (suppressedExcerpt) { event.formData.delete('excerpt'); event.formData.delete('post_excerpt'); }
 } });
 window.addEventListener('pagehide', () => boxObserver.disconnect(), {once: true}); syncBoxes();
 ['short_description','sku','mpn','price'].forEach(key => { window.icAIEditorAdapters['ic-epc/full-' + key] = (field, value) => {
  if (api.isVirtual()) { setField(key === 'short_description' ? 'excerpt' : key, textValue(value)); } return true;
 }; });
 function editCanvas(raw, enabled) {
  const dispatch = wp.data.dispatch('core/editor');
  if (dispatch.__unstableCreateUndoLevel) { dispatch.__unstableCreateUndoLevel(); }
  // One native entity edit owns the tree and staged flag in the same undo event.
  dispatch.editPost({content: raw, blocks: wp.blocks.parse(raw), meta: Object.assign({}, edited().getEditedPostAttribute('meta'), {[api.enabledKey]: enabled})});
 }
 // Extension slots in the product panel (filled by add-ons such as named layouts).
 const productSlots = window.icEpcLayoutSlots = window.icEpcLayoutSlots || {};
 ['IcEpcProductLayoutSource', 'IcEpcProductLayoutActions'].forEach(name => { if (!productSlots[name]) { productSlots[name] = wp.components.createSlotFill(name); } });
 function inheritedDescriptor() {
  const baseline = api.getBaseline();
  return api.inherited ? api.inherited() : {source: baseline.state.source, inherited_layout: baseline.editor.inherited_layout, source_generation: baseline.state.source_generation, copy: null};
 }
 function descriptorCopy(descriptor, baseline) {
  return Object.assign({
   badge: __('Default product layout', 'ecommerce-product-catalog'),
   badge_class: '',
   help: __('Changes to the layout here apply only to this product.', 'ecommerce-product-catalog'),
   edit_url: baseline.state.can_edit_default && baseline.state.management_url ? baseline.state.management_url : '',
   edit_label: __('Edit default layout', 'ecommerce-product-catalog'),
   saved_help: __("Changes to the default layout don't affect this product.", 'ecommerce-product-catalog'),
   unsaved_help: __("After Update this product keeps its own layout. Later changes to the default layout won't affect it.", 'ecommerce-product-catalog'),
   reset_label: __('Reset to default layout', 'ecommerce-product-catalog'),
   reset_open_label: __('Reset to default layout…', 'ecommerce-product-catalog'),
   reset_title: __('Reset to default layout?', 'ecommerce-product-catalog'),
   reset_body: __("This product's own layout is removed and it uses the default product layout again. The description and product data don't change.", 'ecommerce-product-catalog'),
   enable_notice: __('This product will use the default product layout after you click Update.', 'ecommerce-product-catalog')
  }, descriptor && descriptor.copy && typeof descriptor.copy === 'object' ? descriptor.copy : {});
 }
 function enable() {
  const baseline = api.getBaseline(), description = api.getEditedDescription();
  editCanvas(api.merge(baseline.editor.saved_override || inheritedDescriptor().inherited_layout, description), true);
 }
 function reset() {
  editCanvas(api.merge(inheritedDescriptor().inherited_layout, api.getRecoveryDescription()), true);
 }
 // Stage an inherited-source change (e.g. a picked layout) as one undo level. The canvas
 // follows the new inherited layout unless the product has its own layout, or adopt is set.
 function stageInherited(metaPatch, options = {}) {
  const editor = edited(), meta = Object.assign({}, editor.getEditedPostAttribute('meta'), metaPatch || {});
  const raw = editor.getEditedPostContent(), baseline = api.getBaseline();
  const enabledNow = Object.prototype.hasOwnProperty.call(meta, api.enabledKey) ? !!meta[api.enabledKey] : baseline.editor.enabled || config.autoDraft;
  let custom = false;
  try { if (/<!--\s*wp:ic-epc\/layout(?:\s|\/|-->)/.test(raw || '')) { custom = !api.compare(api.split(raw).layout).inherited_equal; } } catch (error) { custom = true; }
  const dispatch = wp.data.dispatch('core/editor');
  if (dispatch.__unstableCreateUndoLevel) { dispatch.__unstableCreateUndoLevel(); }
  if (enabledNow && (options.adopt || !custom)) {
   // Read the descriptor for the patched meta before the edit lands.
   const descriptor = wp.hooks.applyFilters('ic.epc.productLayout.inherited', inheritedDescriptor(), {productId: config.id, meta, baseline});
   const next = api.merge(descriptor && typeof descriptor.inherited_layout === 'string' ? descriptor.inherited_layout : baseline.editor.inherited_layout, api.getEditedDescription());
   dispatch.editPost({content: next, blocks: wp.blocks.parse(next), meta});
  } else {
   dispatch.editPost({meta});
  }
 }
 window.icEpcFullLayoutEditor = {stageInherited};
 function stop() {
  editCanvas(api.getRecoveryDescription(), false);
 }
 function Panel() {
  const state = wp.data.useSelect(select => {
   const editor = select('core/editor'), meta = editor.getEditedPostAttribute('meta') || {};
   return {id: editor.getCurrentPostId(), raw: editor.getEditedPostContent(), meta, dirty: editor.isEditedPostDirty(), dismissed: select(STORE).isDismissed(), request: select(STORE).getRequest()};
  }, []);
  const [dialog, setDialog] = useState(null), trigger = useRef(null);
  const baseline = api.getBaseline(), enabled = Object.prototype.hasOwnProperty.call(state.meta, api.enabledKey) ? !!state.meta[api.enabledKey] : baseline.editor.enabled || config.autoDraft;
  const combined = /<!--\s*wp:ic-epc\/layout(?:\s|\/|-->)/.test(state.raw || '');
  let comparison = {inherited_equal: true, override_equal: false};
  try { if (combined) { comparison = api.compare(api.split(state.raw).layout); } } catch (error) { /* Transport owns the actionable validation notice. */ }
  const custom = !comparison.inherited_equal, savedCustom = custom && baseline.editor.saved_override !== null && comparison.override_equal;
  const pendingEnable = enabled && !baseline.editor.enabled && !config.autoDraft, pendingStop = !enabled && (baseline.editor.enabled || config.autoDraft);
  const descriptor = inheritedDescriptor(), copy = descriptorCopy(descriptor, baseline);
  const missing = descriptor.source !== 'assigned' && baseline.state.source_status !== 'available' && baseline.state.source_status !== 'uncreated';
  const open = (name, event) => { trigger.current = event.currentTarget; setDialog(name); };
  const close = () => { setDialog(null); setTimeout(() => { if (trigger.current && trigger.current.isConnected) { trigger.current.focus(); } }, 0); };
  useEffect(() => {
   const notices = wp.data.dispatch('core/notices');
   notices.removeNotice('ic-epc-standard-page'); notices.removeNotice('ic-epc-mode-pending');
   if (!enabled && !pendingStop && !state.dismissed) {
    notices.createInfoNotice(__('This product shows the standard product page. To arrange its page with blocks, use the block layout.', 'ecommerce-product-catalog'), {id: 'ic-epc-standard-page', isDismissible: false, actions: [
     {label: __('Use block layout', 'ecommerce-product-catalog'), variant: 'primary', onClick: enable},
     {label: __('Not now', 'ecommerce-product-catalog'), variant: 'tertiary', noDefaultClasses: true, onClick: async () => { try { await wp.apiFetch({path: '/ic-epc/v1/product-layout-editor/dismiss', method: 'POST', headers: {'X-WP-Nonce': config.nonce}, data: {id: config.id}}); wp.data.dispatch(STORE).dismiss(); } catch (error) { notices.createErrorNotice(error.message); } }}
    ]});
   } else if (pendingEnable || pendingStop) {
    notices.createSuccessNotice(pendingEnable ? copy.enable_notice : __('This product will show the standard product page after you click Update.', 'ecommerce-product-catalog'), {id: 'ic-epc-mode-pending', isDismissible: false, actions: [{label: __('Undo', 'ecommerce-product-catalog'), onClick: () => wp.data.dispatch('core/editor').undo()}]});
   }
  }, [enabled, pendingEnable, pendingStop, state.dismissed, copy.enable_notice]);
  if (state.id !== config.id) { return null; }
  const label = !enabled ? __('Standard product page', 'ecommerce-product-catalog') : custom ? savedCustom ? __('Customized for this product', 'ecommerce-product-catalog') : __('Customized (not saved yet)', 'ecommerce-product-catalog') : missing ? __('Built-in layout', 'ecommerce-product-catalog') : copy.badge;
  const recreate = () => { window.location.assign(baseline.state.management_url); };
  return el(Fragment, null,
   el(PANEL, {name: 'ic-epc-product-page-layout', title: __('Product page layout', 'ecommerce-product-catalog'), className: 'ic-epc-product-layout-panel', initialOpen: true},
    el('div', {className: 'ic-epc-layout-source'}, el('span', null, enabled ? __('Layout', 'ecommerce-product-catalog') : __('Page', 'ecommerce-product-catalog')), el('span', {className: enabled ? 'ic-epc-source-badge' + (custom ? ' ic-epc-source-custom' : !missing && copy.badge_class ? ' ' + copy.badge_class : '') : 'ic-epc-source-standard'}, label)),
    el(productSlots.IcEpcProductLayoutSource.Slot, {fillProps: {productId: config.id, enabled, custom, savedCustom, missing, descriptor}}),
    !enabled && el(Fragment, null, el(Button, {variant: 'secondary', onClick: enable}, __('Use block layout', 'ecommerce-product-catalog')), el('p', {className: 'ic-epc-layout-help'}, __('The description and product data stay as they are. Takes effect when you click Update.', 'ecommerce-product-catalog'))),
    enabled && el(Fragment, null,
     el('p', {className: 'ic-epc-layout-help'}, custom ? savedCustom ? copy.saved_help : copy.unsaved_help : missing ? (tabConfig.catalogName ? sprintf(
      /* translators: %s: catalog plugin name. */
      __("The default product layout is missing, so this product uses %s's built-in layout.", 'ecommerce-product-catalog'), tabConfig.catalogName
     ) : __("The default product layout is missing, so this product uses EPC's built-in layout.", 'ecommerce-product-catalog')) : copy.help,
      !custom && !missing && copy.edit_url && el(Fragment, null, ' ', el(ExternalLink, {href: copy.edit_url}, copy.edit_label))),
     el('div', {className: 'ic-epc-layout-actions'},
      el(productSlots.IcEpcProductLayoutActions.Slot, {fillProps: {productId: config.id, enabled, custom, savedCustom, missing, descriptor}}),
      custom && el(Button, {variant: 'secondary', onClick: event => savedCustom ? open('reset', event) : reset()}, savedCustom ? copy.reset_open_label : copy.reset_label),
      custom && savedCustom && !missing && config.promo?.visible && el('p', {className: 'ic-epc-layout-help ic-epc-layout-promo'}, __('Reuse this layout on other products or categories: save it as a named layout with Product Page Customizer.', 'ecommerce-product-catalog'), ' ', el(ExternalLink, {href: config.promo.url}, __('Learn more', 'ecommerce-product-catalog'))),
      !custom && missing && baseline.state.can_edit_default && el(Button, {variant: 'secondary', onClick: recreate}, __('Recreate default layout', 'ecommerce-product-catalog')),
      el(toolkit.NewParts, {inherited: !custom}),
      el(Button, {variant: 'secondary', isDestructive: true, className: 'ic-epc-stop-layout', onClick: event => open('stop', event)}, __('Stop using block layout…', 'ecommerce-product-catalog'))))),
   enabled && combined && el(toolkit.HistoryTracker, {enabled: true}),
   dialog && el(Modal, {className: 'ic-epc-layout-dialog', title: dialog === 'stop' ? __('Stop using the block layout?', 'ecommerce-product-catalog') : copy.reset_title, onRequestClose: close},
    el('p', null, dialog === 'stop' ? __("The product shows the standard product page again. Its description and product data don't change. If it has its own layout, that layout is kept, so you can switch back later.", 'ecommerce-product-catalog') : copy.reset_body),
    el('p', null, __('Takes effect when you click Update.', 'ecommerce-product-catalog')),
    el('div', {className: 'ic-epc-layout-dialog-actions'}, el(Button, {variant: 'tertiary', onClick: close}, __('Cancel', 'ecommerce-product-catalog')), el(Button, {variant: 'primary', onClick: () => { if (dialog === 'stop') { stop(); } else { reset(); } close(); }}, dialog === 'stop' ? __('Stop using block layout', 'ecommerce-product-catalog') : __('Reset', 'ecommerce-product-catalog')))));
 }
 // The AI form lives outside the canvas. Collect the current Description at
 // request time, without an edited-content mirror or an AI network dependency.
 if (window.jQuery) {
  window.jQuery.ajaxPrefilter((options, original, xhr) => {
   const data = new URLSearchParams(typeof options.data === 'string' ? options.data : options.data || {});
   if (!['ic_ai_preview_post','ic_ai_submit_answers','ic_ai_generate_list_preview'].includes(data.get('action')) || Number(data.get('object_id') || data.get('post_id')) !== config.id || !data.has('form_data')) { return; }
   const enabled = !!(edited().getEditedPostAttribute('meta') || {})[api.enabledKey];
   if (!api.isVirtual() && !enabled && !api.getBaseline().editor.enabled) { return; }
   try {
    const form = new URLSearchParams(data.get('form_data')); form.set('content', api.getEditedDescription()); form.set('excerpt', fieldValue('excerpt')); form.set('_sku', fieldValue('sku')); form.set('_mpn', fieldValue('mpn')); form.set('_price', fieldValue('price')); ['size_length','size_width','size_height','weight'].forEach(field => form.set('_' + field, fieldValue(field))); data.set('form_data', form.toString()); options.data = data.toString();
   } catch (error) { wp.data.dispatch('core/notices').createErrorNotice(api.errorMessage(error), {id: 'ic-epc-ai-description'}); xhr.abort('invalid-description'); }
  });
 }
 // The native action follows metabox saves on WordPress 6.7+. Core catches
 // metabox request errors internally, so retain that request's outcome too.
 let metaboxSucceeded = null, metaboxError = null;
 wp.apiFetch.use((options, next) => {
  let request;
  try { request = new URL(options.url || '', location.href); } catch (error) { return next(options); }
  if ((options.method || 'GET').toUpperCase() !== 'POST' || request.origin !== location.origin || request.searchParams.get('meta-box-loader') !== '1' || Number(request.searchParams.get('post')) !== config.id) { return next(options); }
  const body = options.body instanceof FormData ? options.body : options.data instanceof FormData ? options.data : null;
  if (body && api.isVirtual()) {
   api.flushBoxAdapters(); const saved = api.getBaseline().editor;
   if (body.has('_thumbnail_id')) { body.set('_thumbnail_id', Number(saved.featured_media || 0) || -1); }
   ['_sku','_mpn','_price','_size_length','_size_width','_size_height','_weight'].forEach(key => { if (body.has(key) && config.inlineWritable?.[key] !== false) { body.set(key, saved.inline_meta?.[key] ?? ''); } });
   Object.entries(providerDescriptors).forEach(([name, descriptor]) => { const values = providerBase(name)?.values || {}; Object.entries(descriptor.controls).forEach(([field, control]) => { const formName = field + (control.array ? '[]' : ''); body.delete(formName); if (control.checkbox && !values[field]) { return; } (control.array ? values[field] || [] : [values[field] ?? '']).forEach(value => body.append(formName, value)); }); });
   ['excerpt','post_excerpt'].forEach(key => { if (suppressedExcerpt) { body.delete(key); } else if (body.has(key)) { body.set(key, saved.excerpt ?? ''); } });
  }
  return Promise.resolve(next(options)).then(response => { metaboxSucceeded = !(response instanceof Response) || response.ok; if (!metaboxSucceeded) { metaboxError = {code: 'http_error'}; } return response; }, error => { metaboxSucceeded = false; metaboxError = error; throw error; });
 });
 wp.hooks.addFilter('editor.__unstableSavePost', 'ic-epc/full-layout-refresh', (promise, options = {}) => { if (edited().getCurrentPostId() === config.id) { api.flushBoxAdapters(); } if (!options.isAutosave && edited().getCurrentPostId() === config.id) { metaboxSucceeded = null; metaboxError = null; } return promise; }, 1000);
 wp.hooks.addAction('editor.savePost', 'ic-epc/full-layout-refresh', async (post, options = {}) => { if (!options.isAutosave && post.id === config.id && post.type === config.type) { if (metaboxSucceeded === false) { throw metaboxError || {code: 'http_error'}; } await api.refreshAfterNativeSave(); } }, 1000);
 wp.plugins.registerPlugin('ic-epc-full-layout', {render: Panel});
 // The picker and the core Product Image panel share native featured_media.
 function EmptyPart({label}) { return el('div', {className: 'ic-epc-empty-part'}, el('strong', null, label), ' — ', __('No value for this product yet. It appears on the page once it\'s filled in.', 'ecommerce-product-catalog')); }
 function ChangedMarker() {
  const marker = useRef(null);
  useEffect(() => {
   const node = marker.current, root = node.parentElement;
   if (!root.matches('[data-ic-epc-clean-field], [data-ic-epc-clean-price]')) { return; }
   const canvas = root.closest('.ic-epc-clean-native-canvas');
   if (!canvas) { return; }
   const frame = root.ownerDocument.defaultView;
   const fit = () => {
    const bounds = canvas.getBoundingClientRect(), dot = node.getBoundingClientRect();
    const left = dot.left - Math.max(bounds.left, 0), right = Math.min(bounds.right, frame.innerWidth) - dot.right;
    node.dataset.icEpcChangeSide = left >= right ? 'left' : 'right';
    node.style.setProperty('--ic-epc-change-space', Math.max(left, right) - 8 + 'px');
   };
   fit();
   root.addEventListener('pointerenter', fit);
   root.addEventListener('focusin', fit);
   frame.addEventListener('resize', fit);
   return () => {
    root.removeEventListener('pointerenter', fit);
    root.removeEventListener('focusin', fit);
    frame.removeEventListener('resize', fit);
   };
  }, []);
  return el('span', {ref: marker, className: 'ic-epc-inline-data-pending', role: 'status'}, el('span', {className: 'ic-epc-change-dot', 'aria-hidden': true}), el('span', {className: 'ic-epc-change-text'}, __('Changed. Save with Update.', 'ecommerce-product-catalog')));
 }
 const changedClass = (props, changed) => (changed ? ' is-inline-changed' : '') + (props.isSelected ? ' is-inline-selected' : '');
 function AdornedInput({id, label, value, onChange, unit, after = true, invalid = false, help}) {
  return el('div', {className: 'ic-epc-adorned-field' + (invalid ? ' is-invalid' : '')},
   el('label', {htmlFor: id}, label), el('div', {className: 'ic-epc-input-group'},
    !after && el('span', {className: 'ic-epc-input-unit', 'aria-hidden': true}, unit),
    el('input', {id, type: 'text', value, onChange: event => onChange(event.target.value), 'aria-invalid': invalid, 'aria-describedby': help ? id + '-help' : undefined}),
    after && el('span', {className: 'ic-epc-input-unit', 'aria-hidden': true}, unit)),
   help && el('p', {id: id + '-help', className: 'ic-epc-layout-help'}, help));
 }
 function BoxLink({part}) {
  const destination = useBoxDestination(part);
  return destination && el(Button, {variant: 'link', className: 'ic-epc-box-link', onClick: () => api.revealBox(destination.id, destination.field, destination.section)}, sprintf(__('Edit %1$s in %2$s ↓', 'ecommerce-product-catalog'), destination.what, destination.title));
 }
 function BoxCopy({part}) {
  const destination = useBoxDestination(part);
  return destination && el('p', {className: 'ic-epc-saved-data-note'}, sprintf(__("Shows what you enter in the %s box below. It's saved when you click Update.", 'ecommerce-product-catalog'), destination.title));
 }

 // One settled request renders all dependent parts. Input handlers only queue it.
 const previewListeners = new Set(), boxBaselines = new Map();
 let previewHTML = {}, previewKey = '', previewTimer, previewSequence = 0, previewSavedGeneration = -1, previewSelection = null, previewVariationsKey = '';
 const previewParts = () => (config.partRegistry || []).filter(part => part.preview_schema && (part.available || part.id.startsWith('epc/')));
 function boxPreviewValues() {
  const values = {};
  previewParts().forEach(part => {
   const section = part.editor_box?.section ? document.querySelector(part.editor_box.section) : null;
   const box = section?.closest('.postbox') || (part.editor_box && document.getElementById(part.editor_box.id));
   const data = {};
   if (box) { Object.entries(part.preview_schema.properties || {}).forEach(([name, schema]) => {
    const selector = '[name="' + name + (schema.type === 'array' ? '[]' : '') + '"]';
    // Native scripts can move a section into its own metabox after bootstrap.
    const local = box.querySelectorAll(selector), nodes = local.length ? local : document.querySelectorAll('.postbox ' + selector);
    if (nodes.length) { data[name] = schema.type === 'array' ? Array.from(nodes, node => node.value) : nodes[0].type === 'checkbox' ? nodes[0].checked ? '1' : '' : nodes[0].value; }
   }); }
   values[part.id] = data;
  });
  return wp.hooks.applyFilters('ic.epc.boxPreviewValues', values, config.partRegistry || []);
 }
 function previewSnapshot() {
  return {fields: Object.fromEntries(Object.keys(fieldDescriptors).filter(name => name !== 'image' && !name.startsWith('provider:')).map(name => [name, fieldValue(name)])), parts: boxPreviewValues(), ...(previewSelection === null ? {} : {selection: previewSelection})};
 }
 function queuePreview() {
  if (edited()?.getCurrentPostId() !== config.id || !api.isVirtual()) { return; }
  const snapshot = previewSnapshot(), generation = wp.data.select(STORE).getRequest().previewGeneration || 0;
  const variationsKey = JSON.stringify(snapshot.parts['epc/variations'] || {});
  if (variationsKey !== previewVariationsKey) {
   // Canvas choices address the current native rows. Reordered or removed rows
   // must use their native defaults instead of keeping a stale option index.
   previewVariationsKey = variationsKey; previewSelection = null; delete snapshot.selection;
  }
  Object.entries(snapshot.parts).forEach(([id, value]) => { if (!boxBaselines.has(id) && Object.keys(value).length) { boxBaselines.set(id, JSON.stringify(value)); } });
  if (generation !== previewSavedGeneration) {
   if (previewSavedGeneration >= 0) { Object.entries(snapshot.parts).forEach(([id, value]) => boxBaselines.set(id, JSON.stringify(value))); }
   previewSavedGeneration = generation;
  }
  const key = JSON.stringify([snapshot, generation]);
  if (key === previewKey) { return; }
  previewKey = key; const sequence = ++previewSequence;
  clearTimeout(previewTimer);
  previewListeners.forEach(listener => listener());
  previewTimer = setTimeout(() => {
   wp.apiFetch({path: '/ic-epc/v1/product-layout-editor/preview', method: 'POST', data: {id: config.id, generation: sequence, ...snapshot}}).then(result => {
    if (sequence !== previewSequence || result.generation !== sequence) { return; }
    previewHTML = result.html; previewListeners.forEach(listener => listener());
   }).catch(() => { /* Keep the last valid render; native field validation owns help. */ });
  }, 400);
 }
 const previewUnsubscribe = wp.data.subscribe(queuePreview);
 document.addEventListener('input', queuePreview);
 document.addEventListener('change', queuePreview);
 const previewObserver = new MutationObserver(queuePreview);
 previewObserver.observe(document.body, {subtree: true, childList: true});
 window.addEventListener('pagehide', () => { previewUnsubscribe(); previewObserver.disconnect(); clearTimeout(previewTimer); }, {once: true});
 function SavedPartRender({props, label, generation}) {
  const [response, setResponse] = useState({html: undefined, error: null});
  const attributes = JSON.stringify(wp.blocks.sanitizeBlockAttributes(props.name, {...props.attributes, ic_context_id: config.id}));
  useEffect(() => {
   let current = true;
   // Refresh the saved callback without discarding its settled output, including
   // an empty-part note. Remounting native SSR loses both during its loading state.
   const request = {path: wp.url.addQueryArgs('/wp/v2/block-renderer/' + props.name, {context: 'edit', attributes: JSON.parse(attributes), post_id: config.id})};
   if (config.cleanCanvas && ['ic-epc/size', 'ic-epc/weight', 'ic-epc/sku', 'ic-epc/mpn'].includes(props.name)) {
    request.headers = {'X-IC-EPC-Native-Preview': '1'};
   }
   wp.apiFetch(request).then(result => {
    if (current) { setResponse({html: result?.rendered || '', error: null}); }
   }).catch(error => {
    if (current) { setResponse(previous => ({...previous, error})); }
   });
   return () => { current = false; };
  }, [props.name, attributes, generation]);
  if (response.error) { return el(wp.components.Placeholder, null, sprintf(__('Error loading block: %s'), response.error.message || __('Unknown error'))); }
  return response.html === undefined ? el(Spinner) : response.html.trim() ? el(wp.element.RawHTML, null, response.html) : el(EmptyPart, {label});
 }
 function PreviewSurface({props, part, label}) {
  const [, update] = useState(0);
  const surface = useRef(null);
  useEffect(() => config.cleanCanvas ? toolkit.watchCleanCanvas(surface.current) : undefined, []);
  useEffect(() => { const listener = () => update(value => value + 1); previewListeners.add(listener); queuePreview(); return () => previewListeners.delete(listener); }, []);
  const html = previewHTML[part?.id];
  useEffect(() => {
   if (!previewSelection || !surface.current) { return; }
   surface.current.querySelectorAll('.variation_select').forEach(node => {
    const name = node.name.replace(/\[\]$/, ''), selected = previewSelection[name] || [], value = node.getAttribute('data-var_lp') || node.value;
    if (node.type === 'checkbox' || node.type === 'radio') { node.checked = selected.includes(value); }
    else { node.value = selected[0] || ''; }
   });
  }, [html]);
  const selectVariation = event => {
   if (!event.target.matches('.variation_select')) { return; }
   const selected = {};
   surface.current.querySelectorAll('.variation_select').forEach(node => {
    const name = node.name.replace(/\[\]$/, '');
    selected[name] ||= [];
    if ((node.type === 'checkbox' || node.type === 'radio') && !node.checked) { return; }
    const value = node.getAttribute('data-var_lp') || node.value;
    if (value !== '') { selected[name].push(value); }
   });
   previewSelection = selected; queuePreview();
  };
  useEffect(() => {
   const node = surface.current;
   // Native selectors arrive as raw HTML, outside React's managed input tree.
   node.addEventListener('change', selectVariation);
   return () => node.removeEventListener('change', selectVariation);
  }, []);
  const preventAction = event => {
   if (event.type === 'submit' || event.target.closest('button,input[type="submit"],a.add_to_cart')) { event.preventDefault(); event.stopPropagation(); }
  };
  const content = html === undefined ? el(SavedPartRender, {props, label, generation: wp.data.select(STORE).getRequest().previewGeneration || 0}) : html.trim() ? el(wp.element.RawHTML, null, html) : el(EmptyPart, {label});
  return el('div', {ref: surface, className: 'ic-epc-preview-surface', onSubmitCapture: preventAction, onClickCapture: preventAction}, content);
 }
 function useBoxDestination(part) {
  const [destination, setDestination] = useState(null);
  useEffect(() => {
   const descriptor = part?.editor_box; if (!descriptor || !config.id) { return; }
   const resolve = () => {
    const section = descriptor.section ? document.querySelector(descriptor.section) : null;
    const box = section?.closest('.postbox') || document.getElementById(descriptor.id);
    const title = box?.querySelector('.hndle')?.textContent.trim();
    if (box && title) { setDestination({id: box.id, title, section: descriptor.section, field: descriptor.field, what: descriptor.what}); return true; }
    return false;
   };
   if (resolve()) { return; }
   const observer = new MutationObserver(() => { if (resolve()) { observer.disconnect(); } }); observer.observe(document.body, {subtree: true, childList: true}); return () => observer.disconnect();
  }, [part?.id]);
  return destination;
 }
 function EditDestination({props, part, sidebar}) {
  const destination = useBoxDestination(part), returnFocus = useRef(false);
  const open = wp.data.useSelect(select => select('core/interface')?.getActiveComplementaryArea?.('core'), []);
  useEffect(() => {
   if (open || !returnFocus.current) { return; }
   returnFocus.current = false;
   const docs = [document, ...Array.from(document.querySelectorAll('iframe'), frame => frame.contentDocument).filter(Boolean)];
   docs.map(doc => doc.querySelector('[data-block="' + props.clientId + '"]')).find(Boolean)?.focus();
  }, [open]);
  if (!sidebar && !destination) { return null; }
  const reveal = () => {
   if (!sidebar) { api.revealBox(destination.id, destination.field, destination.section); return; }
   returnFocus.current = true;
   wp.data.dispatch('core/interface')?.enableComplementaryArea?.('core', 'edit-post/block');
   let tries = 0;
   const focus = () => {
    const input = document.querySelector('.block-editor-block-inspector input:not([disabled]):not([type="hidden"]), .block-editor-block-inspector textarea:not([disabled]), .block-editor-block-inspector select:not([disabled])');
    if (input && input.getClientRects().length) { input.focus(); } else if (++tries < 30) { setTimeout(focus, 30); }
   }; setTimeout(focus, 0);
  };
  return el(wp.blockEditor.BlockControls, null, el(wp.components.ToolbarGroup, null, el(wp.components.ToolbarButton, {onClick: reveal}, sidebar ? __('Edit in sidebar', 'ecommerce-product-catalog') : sprintf(__('Edit in %s', 'ecommerce-product-catalog'), destination.title))));
 }

 function ProductMeasurements({props, part, blockProps}) {
  const fields = part.id === 'epc/size' ? ['size_length','size_width','size_height'] : ['weight'];
  const values = wp.data.useSelect(() => Object.fromEntries(fields.map(field => [field, fieldValue(field)])), []);
  const generation = wp.data.useSelect(select => select(STORE).getRequest().previewGeneration || 0, []);
  const changed = fields.some(field => values[field] !== textValue(api.getBaseline().editor.inline_meta?.['_' + field]));
  const filled = fields.some(field => values[field] !== '');
  const label = fields.length > 1 ? __('Product Size', 'ecommerce-product-catalog') : part.label;
  return el(Fragment, null,
   el(wp.blockEditor.InspectorControls, null, el(wp.components.PanelBody, {title: label},
    fields.length > 1 && el('div', {className: 'ic-epc-measurements-label'}, __('Size', 'ecommerce-product-catalog')),
    el('div', {className: fields.length > 1 ? 'ic-epc-measurements' : ''}, fields.map(field => el(AdornedInput, {key: field, id: 'ic-epc-' + props.clientId + '-' + field, label: fieldDescriptors[field].label, unit: fieldDescriptors[field].unit, value: values[field], onChange: value => setField(field, value)}))),
    el('p', {className: 'ic-epc-layout-help'}, __('Changes save with Update.', 'ecommerce-product-catalog')))),
   el('div', {...blockProps, tabIndex: 0, className: blockProps.className + ' ic-epc-inline-measurements' + changedClass(props, changed)},
    changed && el(ChangedMarker),
    el(PreviewSurface, {props, part, label})));
 }
 function icTextSize(values, fields) { return fields.map(field => values[field]).filter(value => value !== '').join(' × ') + ' ' + fieldDescriptors.size_length.unit; }
 function ProductImage({props, blockProps}) {
  const image = wp.data.useSelect(select => Number(select('core/editor').getEditedPostAttribute('featured_media') || 0), []);
  const media = wp.data.useSelect(select => image ? select('core').getMedia(image) : null, [image]);
  const saved = wp.data.useSelect(select => { select(STORE).getRequest(); return Number(api.getBaseline().editor.featured_media || 0); }, []);
  const trigger = useRef(null), partRef = useRef(null);
  const imageRef = wp.compose.useMergeRefs([blockProps.ref, partRef]);
  const changed = image !== saved;
  const inline = config.state.inline_data;
  const help = changed ? image ? __('Image changed. Save with Update.', 'ecommerce-product-catalog') : __('Image removed. Save with Update.', 'ecommerce-product-catalog') : __('Changes save with Update.', 'ecommerce-product-catalog');
  const focus = () => setTimeout(() => { const node = trigger.current?.isConnected ? trigger.current : partRef.current; node?.focus(); }, 0);
  const edit = value => { setProductImage(value); focus(); };
  const picker = (toolbar = false) => el(wp.blockEditor.MediaUploadCheck, null,
   el(wp.blockEditor.MediaUpload, {allowedTypes: ['image'], value: image, onClose: focus, onSelect: selected => {
    if (!selected?.id) { focus(); return; }
    rememberImage(selected);
    edit(Number(selected.id));
   }, render: ({open}) => el(toolbar ? wp.components.ToolbarButton : Button, {variant: image ? 'secondary' : 'primary', onClick: event => { trigger.current = event.currentTarget; open(); }}, image ? toolbar ? __('Replace', 'ecommerce-product-catalog') : __('Replace image', 'ecommerce-product-catalog') : __('Select image', 'ecommerce-product-catalog'))}));
  const cached = imageMedia.get(image);
  const url = image ? media?.media_details?.sizes?.large?.source_url || cached?.sizes?.large?.url || media?.source_url || cached?.source_url : inline.default_image;
  const picture = className => url ? el('img', {className, src: url, alt: media?.alt_text || ''}) : el(Spinner);
  return el(Fragment, null,
   el(wp.blockEditor.BlockControls, null, el(wp.components.ToolbarGroup, null, picker(true))),
   el(wp.blockEditor.InspectorControls, null,
    el(wp.components.PanelBody, {title: __('Product Image', 'ecommerce-product-catalog')}, el('p', null, __("Shows the product's own image.", 'ecommerce-product-catalog'))),
    el(wp.components.PanelBody, {title: __('Product image', 'ecommerce-product-catalog')},
     image > 0 && picture('ic-epc-inline-image-thumb'),
     el('div', {className: 'ic-epc-inline-image-actions'}, picker(), image > 0 && el(Button, {variant: 'secondary', isDestructive: true, onClick: event => { trigger.current = event.currentTarget; edit(0); }}, __('Remove image', 'ecommerce-product-catalog'))),
     el('p', {className: 'ic-epc-layout-help'}, help, !changed && !image && el(Fragment, null, ' ', __('The default image is set in', 'ecommerce-product-catalog'), ' ', el('a', {href: inline.settings_url, target: '_top'}, __('Product page settings', 'ecommerce-product-catalog')), '.')))),
   el('div', {...blockProps, ref: imageRef, tabIndex: 0, className: blockProps.className + changedClass(props, changed)},
    changed && el(ChangedMarker),
    picture('ic-epc-inline-image'),
    !image && !changed && el('p', {className: 'ic-epc-layout-help'}, __('No product image yet. The page shows the default product image.', 'ecommerce-product-catalog'))));
 }

 function ProductText({props, part, blockProps, field}) {
  const value = wp.data.useSelect(() => fieldValue(field), []);
  const [editing, setEditing] = useState(false), input = useRef(null);
  const saved = field === 'excerpt' ? api.getBaseline().editor.excerpt : api.getBaseline().editor.inline_meta?.['_' + field];
  const changed = value !== textValue(saved), excerpt = field === 'excerpt';
  useEffect(() => { if (editing) { input.current?.focus(); } }, [editing]);
  useEffect(() => { if (!props.isSelected) { setEditing(false); } }, [props.isSelected]);
  const edit = () => setEditing(true);
  return el(Fragment, null,
   excerpt && el(wp.blockEditor.BlockControls, null, el(wp.components.ToolbarGroup, null, el(wp.components.ToolbarButton, {onClick: edit}, __('Edit', 'ecommerce-product-catalog')))),
   el(wp.blockEditor.InspectorControls, null, el(wp.components.PanelBody, {title: part.label},
    excerpt ? el('p', {className: 'ic-epc-layout-help'}, __('Click the text to edit it. Changes save with Update.', 'ecommerce-product-catalog')) : el(Fragment, null,
     el(wp.components.TextControl, {label: fieldDescriptors[field]?.label || part.label, value, onChange: value => setField(field, value)}), el('p', {className: 'ic-epc-layout-help'}, __('Changes save with Update.', 'ecommerce-product-catalog'))))),
   el('div', {...blockProps, className: blockProps.className + ' ic-epc-inline-text' + changedClass(props, changed), tabIndex: 0,
    // Mobile block focus can scroll the click target away before mouseup.
    onMouseDown: event => { blockProps.onMouseDown?.(event); if (excerpt && !editing && event.button === 0) { event.preventDefault(); edit(); } },
    onClick: event => { blockProps.onClick?.(event); if (excerpt) { edit(); } },
    onKeyDown: event => { blockProps.onKeyDown?.(event); if (excerpt && event.key === 'Enter' && !editing) { event.preventDefault(); edit(); } }},
    changed && el(ChangedMarker),
    excerpt && editing ? el(wp.blockEditor.RichText, {ref: input, tagName: 'div', className: 'ic-epc-inline-excerpt shortdesc', value, onChange: value => setField(field, value), placeholder: __('Write a short description…', 'ecommerce-product-catalog'), 'aria-label': part.label}) : el(PreviewSurface, {props, part, label: part.label})));
 }
 function MissingQuoteAction({selected}) {
  const blocks = wp.data.useSelect(select => select('core/block-editor').getBlocks(), []);
  const registry = wp.data.useRegistry();
  if (!selected) { return null; }
  const history = toolkit.layoutHistory(blocks);
  const action = (config.partRegistry || []).find(part => part.available && ['epc/quote-action','quote-cart/quote-button'].includes(part.id));
  if (!action || !history.removed.includes(action.id)) { return null; }
  const visit = nodes => nodes.some(node => (node.name === 'ic-epc/part' ? node.attributes.partId === action.id : node.name === action.block_name) || visit(node.innerBlocks || []));
  if (visit(blocks)) { return null; }
  return el('p', {className: 'ic-epc-removed-action-note'}, __('This layout has no Product Quote Action part, so the page shows no Add to Inquiry button.', 'ecommerce-product-catalog'), ' ', el(Button, {variant: 'link', onClick: () => toolkit.addParts([action], registry)}, __('Add it back', 'ecommerce-product-catalog')));
 }

 function ProductPrice({props, part, blockProps}) {
  const value = wp.data.useSelect(() => fieldValue('price'), []);
  const request = wp.data.useSelect(select => select(STORE).getRequest(), []);
  const providerIntent = wp.data.useSelect(select => select('core/editor').getEditedPostAttribute('ic_epc_inline_providers'), []);
  const baseline = api.getBaseline().editor, context = api.getPriceContext(), changed = value !== textValue(baseline.inline_meta?._price);
  const readonly = context.readonly;
  const escaped = value => String(value).replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const integer = context.thousands ? '(?:[1-9](?:[0-9]*|[0-9]{0,2}(?:' + escaped(context.thousands) + '[0-9]{3})*)|0)' : '(?:[1-9][0-9]*|0)';
  const valid = value === '' || new RegExp('^' + integer + (context.precision ? '(?:' + escaped(context.decimal) + '[0-9]{1,' + context.precision + '})?' : '') + '$').test(value);
  const example = '189' + context.decimal + '00';
  const space = context.space ? ' ' : '', formatted = context.position === 'after' ? value + space + context.currency : context.currency + space + value;
  const discountId = 'ic-epc-price-discount-' + props.clientId;
  // Trusted render-only filters replace keyed sections, preserving other slots.
  // Context contains safe display data; callbacks must not edit entity state.
  const sections = readonly ? {} : wp.hooks.applyFilters('ic.epc.inlinePriceSidebarSections', {discount: context.discount?.available ? null :
   el('section', {className: 'ic-epc-price-sidebar-section ic-locked-setting', 'aria-labelledby': discountId + '-heading'},
    el('h3', {id: discountId + '-heading', className: 'ic-epc-price-sidebar-heading is-locked'}, el('span', {className: 'ic-lock', 'aria-hidden': true}), __('Discount', 'ecommerce-product-catalog')),
    el('div', {dangerouslySetInnerHTML: {__html: (context.discount?.note || '').replace(/ic-epc-price-discount-note/g, discountId + '-note').replace(/<a\b/g, '<a target="_blank" rel="noopener" aria-describedby="' + discountId + '-note" aria-label="' + __('See extensions (opens in a new tab)', 'ecommerce-product-catalog').replace(/&/g, '&amp;').replace(/"/g, '&quot;') + '"')}}))
  }, {context, clientId: props.clientId, revealBox: api.revealBox});
  return el(Fragment, null,
   el(wp.blockEditor.InspectorControls, null,
    el(wp.components.PanelBody, {title: __('Product Price', 'ecommerce-product-catalog')},
     readonly ? el('p', null, context.owner, ' ', el(Button, {variant: 'link', onClick: () => api.revealBox('al_product_details', '[name="_price"]')}, __('Edit it in Product details', 'ecommerce-product-catalog'))) : el(Fragment, null,
      el(AdornedInput, {id: 'ic-epc-price-' + props.clientId, label: __('Price', 'ecommerce-product-catalog'), value, onChange: value => setField('price', value), unit: context.currency, after: context.position === 'after', invalid: !valid, help: valid ? undefined : sprintf(__('Enter a price like %s.', 'ecommerce-product-catalog'), example)}),
      Object.entries(sections).map(([key, section]) => el(Fragment, {key}, section)),
      el('p', {className: 'ic-epc-layout-help'}, __('Changes save with Update.', 'ecommerce-product-catalog'))))),
   el('div', {...blockProps, tabIndex: 0, 'data-ic-epc-clean-price': config.cleanCanvas ? '1' : undefined, className: blockProps.className + ' ic-epc-inline-price' + changedClass(props, changed)},
    changed && el(ChangedMarker),
    el(PreviewSurface, {props, part, label: __('Product Price', 'ecommerce-product-catalog')}),
    el(MissingQuoteAction, {selected: props.isSelected})));
 }
 // Saved-data preview attributes exist only in this render call, never in the tree.
 function PartPreview({props, part}) {
  const blockProps = wp.blockEditor.useBlockProps({
   className: 'ic-epc-editor-part',
   'data-ic-epc-clean-field': toolkit.cleanField(part)
  });
  const generation = wp.data.useSelect(select => select(STORE).getRequest().previewGeneration || 0, []);
  const [, updateBox] = useState(0);
  useEffect(() => { const listener = () => updateBox(value => value + 1); previewListeners.add(listener); return () => previewListeners.delete(listener); }, []);
  const boxValues = boxPreviewValues()[part?.id] || {};
  const boxChanged = boxBaselines.has(part?.id) && boxBaselines.get(part.id) !== JSON.stringify(boxValues);
  const attributes = Object.assign({}, props.attributes, {ic_context_id: config.id});
  const label = props.attributes.partLabel || (part && part.label) || __('Product part', 'ecommerce-product-catalog');
  const owner = props.attributes.extensionName || (part && part.extension_name) || __('its extension', 'ecommerce-product-catalog');
  if (!config.tabs?.unlocked && (props.attributes.requiredFeature || part?.required_feature) === 'custom-product-tabs') { return el('div', blockProps, el('strong', null, label), el(window.icEpcProductTabs.LockNote, {id: 'ic-epc-part-note-' + props.clientId})); }
  const unavailable = props.name === 'ic-epc/part' && (!part || !part.available);
  if (unavailable) {
   const title = __('Unavailable part', 'ecommerce-product-catalog');
   return el(Fragment, null,
    el(wp.blockEditor.InspectorControls, null, el(wp.components.PanelBody, {title}, el('p', null, part ? label : sprintf(__('%1$s (%2$s). Nothing is shown on the product page while %2$s is inactive. Its settings are kept.', 'ecommerce-product-catalog'), label, owner)))),
    el('div', blockProps,
     el('span', {className: 'ic-epc-unavailable-label'}, title),
     el('div', {className: 'ic-epc-unavailable-part'}, el('strong', null, label), !part && ' — ', !part && sprintf(__('Unavailable because %1$s is not active. It\'s kept in this layout and shows again when %1$s is active.', 'ecommerce-product-catalog'), owner), ' ',
      el(Button, {variant: 'link', onClick: () => wp.data.dispatch('core/block-editor').removeBlock(props.clientId)}, __('Remove block', 'ecommerce-product-catalog')))));
  }
  if ((part?.id === 'epc/size' && fieldDescriptors.size_length) || (part?.id === 'epc/weight' && fieldDescriptors.weight)) { return el(ProductMeasurements, {props, part, blockProps}); }
  if (fieldDescriptors.price && (part?.id === 'epc/price-table' || part?.replaces?.includes('epc/price-table'))) { return el(ProductPrice, {props, part, blockProps}); }
  const field = {'epc/short-description': 'excerpt', 'epc/sku': 'sku', 'epc/mpn': 'mpn'}[part?.id];
  if (field && fieldDescriptors[field]) { return el(ProductText, {props, part, blockProps, field}); }
  if (part?.id === 'epc/image-gallery' && config.state.inline_data?.can_edit_image) { return el(ProductImage, {props, blockProps}); }
  return el(Fragment, null,
   el(wp.blockEditor.InspectorControls, null, el(wp.components.PanelBody, {title: label}, el(BoxCopy, {part}), el(BoxLink, {part}))),
   el('div', {...blockProps, className: blockProps.className + changedClass(props, boxChanged)},
    boxChanged && el(ChangedMarker),
    el(PreviewSurface, {props, part, label})));
 }
 wp.hooks.addFilter('editor.BlockEdit', 'ic-epc/full-layout-parts', BlockEdit => function (props) {
  const active = wp.data.useSelect(select => select('core/editor').getCurrentPostId() === config.id && /<!--\s*wp:ic-epc\/layout(?:\s|\/|-->)/.test(select('core/editor').getEditedPostContent() || ''), []);
  const part = (config.partRegistry || []).find(item => props.name === 'ic-epc/part' ? item.id === props.attributes.partId : item.block_name === props.name);
  if (!active || props.name === 'ic-epc/description' || (!part && props.name !== 'ic-epc/part')) { return el(BlockEdit, props); }
  const sidebar = !!({'epc/price-table': fieldDescriptors.price, 'epc/sku': fieldDescriptors.sku, 'epc/mpn': fieldDescriptors.mpn, 'epc/size': fieldDescriptors.size_length, 'epc/weight': fieldDescriptors.weight}[part?.id] || (part?.replaces?.includes('epc/price-table') && fieldDescriptors.price));
  return el(Fragment, null, el(EditDestination, {props, part, sidebar}), el(PartPreview, {props, part}));
 });
})(window.wp, window.icEpcFullLayoutConfig, window.icEpcFullLayout);
