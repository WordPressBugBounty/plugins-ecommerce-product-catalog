(function (wp) {
 'use strict';
 const {createElement: el, Fragment, useState, useEffect, useRef, useLayoutEffect, createPortal} = wp.element;
 const {__, sprintf} = wp.i18n, {InspectorControls, useBlockProps, useInnerBlocksProps, InnerBlocks} = wp.blockEditor;
 const {PanelBody, SelectControl, TextControl, Button, Notice} = wp.components;
 const config = () => window.icEpcFullLayoutConfig || window.icEpcProductLayoutConfig || {};
 const options = () => config().tabs || window.icEpcTabsConfig || {unlocked: false, donors: []};
 const STORE = 'ic-epc/tabs-editor';
 const addTabId = parent => 'ic-epc-add-tab-' + parent;
 const LockedTabContext = wp.element.createContext(false);
 wp.data.registerStore(STORE, {reducer: (state = {}, action) => action.type === 'OPEN' ? {...state, [action.parent]: action.id} : state,
  actions: {open: (parent, id) => ({type: 'OPEN', parent, id})}, selectors: {getOpen: (state, parent) => state[parent]}});
 function nativeTab(attrs, children) {
  const partId = options().nativeTabs?.[attrs.tabId];
  if (!partId || attrs.legacyOrigin !== undefined) { return false; }
  if (!children.length) { return true; }
  const [child] = children;
  return children.length === 1 && child.name === 'ic-epc/part' && child.attributes.partId === partId && !child.innerBlocks?.length;
 }
 function lockedTab(attrs, children = []) {
  if (attrs.tabId?.startsWith('native-')) { return !nativeTab(attrs, children); }
  return !options().unlocked && !['epc/description','epc/attributes'].includes(attrs.tabId) && !attrs.legacyOrigin;
 }
 function LockNote({id, canvas = false}) {
  // The locked tab owns its one content note; nested premium parts retain
  // their labels without repeating the same note inside the inert pane.
  const inLockedTab = wp.element.useContext(LockedTabContext);
  if (inLockedTab) { return null; }
  let html = (options().note || '').replace(/ic-epc-tabs-lock-note/g, id).replace(/<a\b/g, '<a target="_blank" rel="noopener"');
  if (canvas) { html = html.replace(/<a\b/g, '<a tabindex="-1"'); }
  return el('div', {className: 'ic-epc-tab-lock-note' + (canvas ? ' ic-epc-tab-canvas-description' : ''), dangerouslySetInnerHTML: {__html: html}});
 }
 function AddTab({parent, canvas = false, active = false, mode = 'tabs', clean = false}) {
  const id = 'ic-epc-tabs-lock-' + parent + (canvas ? '-canvas' : '-sidebar');
  const locked = !options().unlocked;
  const add = () => { if (locked) { return; } const tab = wp.blocks.createBlock('ic-epc/tab', {title: '', tabId: 'custom-' + crypto.randomUUID()}); wp.data.dispatch('core/block-editor').insertBlock(tab, undefined, parent); wp.data.dispatch(STORE).open(parent, tab.clientId); };
  const lockedProps = locked ? {href: options().url, target: '_blank', rel: 'noopener', role: 'button',
   'aria-label': __('Add tab – available with premium extensions (opens in a new tab)', 'ecommerce-product-catalog'),
   'aria-describedby': id, 'data-ic-locked': 'custom-product-tabs', onKeyDown: event => { if (event.key === ' ') { event.preventDefault(); if (!event.repeat) { event.currentTarget.click(); } } }} : {};
  if (canvas) {
   const activate = () => locked ? wp.data.dispatch(STORE).open(parent, addTabId(parent)) : add();
   return el('h3', {className: 'catalog-header ic-epc-tab-header ic-epc-add-tab-heading' + (active ? ' active' : '')},
    el('a', {id: addTabId(parent) + '-header', href: '#' + addTabId(parent) + '-panel', 'aria-label': clean ? __('Add tab', 'ecommerce-product-catalog') : undefined, className: 'ic-epc-add-tab-header' + (locked ? ' is-locked' : ''), role: mode === 'tabs' ? 'tab' : 'button', 'aria-selected': mode === 'tabs' ? active : undefined, 'aria-expanded': mode !== 'tabs' ? active : undefined, 'aria-controls': addTabId(parent) + '-panel', 'data-ic-locked': locked ? 'custom-product-tabs' : undefined,
     onClick: event => { event.preventDefault(); activate(); }, onKeyDown: event => { if (event.key === ' ' || event.key === 'Enter') { event.preventDefault(); if (!event.repeat) { activate(); } } }}, locked && el('span', {className: 'ic-lock', 'aria-hidden': true}), locked || clean ? __('Add tab', 'ecommerce-product-catalog') : '+'));

  }
  return el('div', {className: 'ic-epc-tab-add ic-epc-tab-add-sidebar' + (locked ? ' ic-locked-setting' : '')},
   el(Button, {variant: 'secondary', className: 'ic-epc-add-tab' + (locked ? ' is-locked' : ''), onClick: locked ? undefined : add, ...lockedProps}, locked && el('span', {className: 'ic-lock', 'aria-hidden': true}), __('+ Add tab', 'ecommerce-product-catalog')),
   locked && el(LockNote, {id}));
 }
 function cleanFollow(attributes) {
  return config().cleanCanvas && options().pageTemplate === 'clean-formatted' && (!attributes.showAs || attributes.showAs === 'follow');
 }
 function previewMode(attributes) {
  if (attributes.showAs && attributes.showAs !== 'follow') { return attributes.showAs; }
  return cleanFollow(attributes) || ['boxed', 'tabs'].includes(options().pageTemplate || 'boxed') ? 'tabs' : 'sections';
 }
 function TabsEdit({clientId, attributes, setAttributes}) {
  const children = wp.data.useSelect(select => select('core/block-editor').getBlocks(clientId), [clientId]);
  const selected = wp.data.useSelect(select => select('core/block-editor').getSelectedBlockClientId(), []);
  const storedOpen = wp.data.useSelect(select => select(STORE).getOpen(clientId), [clientId]);
  const active = storedOpen === addTabId(clientId) && !options().unlocked || children.some(child => child.clientId === storedOpen) ? storedOpen : children[0]?.clientId;
  useEffect(() => {
   const be = wp.data.select('core/block-editor');
   const child = children.find(tab => tab.clientId === selected || be.getClientIdsOfDescendants([tab.clientId]).includes(selected));
   if (child && child.clientId !== active) { wp.data.dispatch(STORE).open(clientId, child.clientId); }
  }, [selected, clientId]);
  const mode = previewMode(attributes);
  const clean = cleanFollow(attributes);
  const props = useBlockProps({'data-ic-clean-follow': clean ? '1' : undefined, className: 'after-product-details ic-epc-product-tabs ic-epc-tabs-editor ic-epc-tabs-' + mode + (mode === 'tabs' ? ' ic_tabs_container' : mode === 'accordion' ? ' ic_accordion_container' : '')});
  const inner = useInnerBlocksProps({className: 'ic-epc-tabs-editor-panes'}, {allowedBlocks: ['ic-epc/tab'], orientation: 'horizontal', templateLock: false, renderAppender: false});
  const headers = useRef(null);
  const [editing, setEditing] = useState(null);
  function open(id, focus = false) { wp.data.dispatch(STORE).open(clientId, id); wp.data.dispatch('core/block-editor').selectBlock(id); if (focus) { setTimeout(() => headers.current?.querySelector('[data-tab-client="' + id + '"]')?.focus(), 0); } }
  const noteId = 'ic-epc-tabs-lock-' + clientId + '-canvas';
  return el(Fragment, null,
   el(InspectorControls, null,
    el(PanelBody, {title: __('Product Tabs', 'ecommerce-product-catalog')}, el('p', null, __('Shows its tabs as tabs, sections or an accordion, depending on the product page style.', 'ecommerce-product-catalog'))),
    el(PanelBody, {title: __('Show as', 'ecommerce-product-catalog')}, el(SelectControl, {label: __('Show as', 'ecommerce-product-catalog'), hideLabelFromVision: true, value: attributes.showAs || 'follow', options: [{value: 'follow', label: __('Follow product page style', 'ecommerce-product-catalog')}, {value: 'tabs', label: __('Tabs', 'ecommerce-product-catalog')}, {value: 'sections', label: __('Sections', 'ecommerce-product-catalog')}, {value: 'accordion', label: __('Accordion', 'ecommerce-product-catalog')}], onChange: showAs => setAttributes({showAs})}), el('p', {className: 'description'}, __('“Follow” uses Tabs with Formatted and Sections with Plain (and Formatted Sections). On narrow screens tabs become an accordion; sections stay sections.', 'ecommerce-product-catalog'))),
    el(PanelBody, {title: __('Add tab', 'ecommerce-product-catalog')}, el(AddTab, {parent: clientId})),
    el(PanelBody, {title: __('Tabs', 'ecommerce-product-catalog')}, el('ol', null, children.map(tab => el('li', {key: tab.clientId}, el(Button, {variant: 'link', onClick: () => open(tab.clientId)}, tab.attributes.title || __('Tab', 'ecommerce-product-catalog'))))), el('p', {className: 'description'}, __('To reorder, click a tab and use the ‹ › arrows in its toolbar, or drag it in List View.', 'ecommerce-product-catalog')))),
   el('div', props,
    el('div', {className: 'ic-epc-tab-headers' + (mode === 'tabs' ? ' ic_tabs' : mode === 'sections' && options().pageTemplate === 'sections' && options().formattedSections ? ' ic-sections-headers' : ''), role: mode === 'tabs' ? 'tablist' : undefined, 'aria-label': __('Product Tabs', 'ecommerce-product-catalog'), ref: headers}, mode === 'tabs' ? children.map((tab, index) => el('h3', {key: tab.clientId, className: 'catalog-header ic-epc-tab-header' + (active === tab.clientId ? ' active' : '')}, editing === tab.clientId ? el('input', {className: 'ic-epc-tab-title-input', autoFocus: true, 'aria-label': __('Title', 'ecommerce-product-catalog'), value: tab.attributes.title, onChange: event => wp.data.dispatch('core/block-editor').updateBlockAttributes(tab.clientId, {title: event.target.value}), onBlur: () => setEditing(null), onKeyDown: event => { if (event.key === 'Enter' || event.key === 'Escape') { setEditing(null); } }}) : el('a', {href: '#ic-epc-pane-' + tab.clientId, role: mode === 'tabs' ? 'tab' : undefined, 'data-tab-client': tab.clientId, className: lockedTab(tab.attributes, tab.innerBlocks) ? 'is-locked' : '', 'aria-selected': mode === 'tabs' ? active === tab.clientId : undefined, 'aria-controls': 'ic-epc-pane-' + tab.clientId, tabIndex: active === tab.clientId ? 0 : -1, onClick: event => { event.preventDefault(); open(tab.clientId); }, onDoubleClick: () => setEditing(tab.clientId), onKeyDown: event => { const target = event.key === 'ArrowRight' ? (index + 1) % children.length : event.key === 'ArrowLeft' ? (index + children.length - 1) % children.length : event.key === 'Home' ? 0 : event.key === 'End' ? children.length - 1 : -1; if (target >= 0) { event.preventDefault(); open(children[target].clientId, true); } }}, tab.attributes.title || __('Tab', 'ecommerce-product-catalog')))) : mode === 'sections' && options().pageTemplate === 'sections' && options().formattedSections ? children.map(tab => el('a', {key: tab.clientId, href: '#ic-epc-pane-' + tab.clientId, onClick: event => { event.preventDefault(); open(tab.clientId); }}, el('h3', {className: 'catalog-header'}, tab.attributes.title || __('Tab', 'ecommerce-product-catalog')))) : null, mode !== 'accordion' && el(AddTab, {parent: clientId, canvas: true, active: active === addTabId(clientId), mode, clean})),
    !options().unlocked && active === addTabId(clientId) && el('div', {id: addTabId(clientId) + '-panel', className: 'ic-epc-add-tab-panel ic-epc-tab-panel', role: 'tabpanel', 'aria-labelledby': addTabId(clientId) + '-header'}, el('p', null, __('Available with Product Page Customizer and other premium extensions.', 'ecommerce-product-catalog'), ' ', el('a', {href: options().url, target: '_blank', rel: 'noopener'}, __('See extensions', 'ecommerce-product-catalog')))), el('div', inner, inner.children, mode === 'accordion' && el('div', {className: 'ic-epc-tab-headers'}, el(AddTab, {parent: clientId, canvas: true, active: active === addTabId(clientId), mode})))));
 }
 function TabEdit(props) {
  const {clientId, attributes, setAttributes} = props;
  const state = wp.data.useSelect(select => { const be = select('core/block-editor'), parent = be.getBlockRootClientId(clientId), siblings = be.getBlocks(parent), open = select(STORE).getOpen(parent); return {active: (open === addTabId(parent) && !options().unlocked || siblings.some(tab => tab.clientId === open) ? open : siblings[0]?.clientId) === clientId, mode: previewMode(be.getBlock(parent)?.attributes || {}), clean: cleanFollow(be.getBlock(parent)?.attributes || {}), removable: be.canRemoveBlocks([clientId]), children: be.getBlocks(clientId)}; }, [clientId]);
  useEffect(() => { if (!attributes.tabId && options().unlocked) { setAttributes({tabId: 'custom-' + crypto.randomUUID()}); } }, [attributes.tabId]);
  const native = nativeTab(attributes, state.children), locked = lockedTab(attributes, state.children), id = 'ic-epc-tab-note-' + clientId;
  const blockProps = useBlockProps({className: 'ic-epc-tab-editor ic-epc-tab-panel' + (state.mode === 'tabs' ? ' ic_tab_content' + (state.active ? ' active' : '') : state.mode === 'sections' && options().pageTemplate === 'sections' && options().formattedSections ? ' ic-section' : '') + (attributes.tabId === 'epc/description' ? ' product-description' : attributes.tabId === 'epc/attributes' ? ' product-features' : '') + (locked ? ' is-locked' : ''), style: state.active || state.mode !== 'tabs' ? {} : {display: 'none'}, id: 'ic-epc-pane-' + clientId, role: 'tabpanel', 'aria-describedby': locked ? id : undefined});
  const inner = useInnerBlocksProps({className: 'ic-epc-tab-inner' + (state.mode === 'accordion' ? ' ic_accordion_content_container' : ''), style: state.mode === 'accordion' && !state.active ? {display: 'none'} : undefined, inert: locked ? '' : undefined}, {templateLock: false, allowedBlocks: native ? ['ic-epc/part'] : undefined, renderAppender: locked || native ? false : window.icEpcProductLayoutConfig && state.clean && !state.children.length ? InnerBlocks.DefaultBlockAppender : InnerBlocks.ButtonBlockAppender});
  return el(Fragment, null, el(InspectorControls, null, el(PanelBody, {title: __('Tab', 'ecommerce-product-catalog')}, el(TextControl, {label: __('Title', 'ecommerce-product-catalog'), value: attributes.title, onChange: title => setAttributes({title})}), el('p', {className: 'description'}, __('Empty tabs are hidden on the product page.', 'ecommerce-product-catalog')), el(Button, {isDestructive: true, variant: 'secondary', disabled: !state.removable, onClick: () => wp.data.dispatch('core/block-editor').removeBlock(clientId)}, __('Remove tab', 'ecommerce-product-catalog')))),
   el('div', blockProps, state.mode !== 'tabs' && el('h3', {className: 'catalog-header ic-epc-tab-header' + (state.mode === 'accordion' && state.active ? ' open' : ''), onClick: () => wp.data.dispatch('core/block-editor').selectBlock(clientId)}, attributes.title), locked && el(LockNote, {id}), el(LockedTabContext.Provider, {value: locked}, el('div', inner))));
 }
 wp.blocks.registerBlockType('ic-epc/tabs', {apiVersion: 3, title: __('Product Tabs', 'ecommerce-product-catalog'), description: __('Group product information into tabs that follow the product page style.', 'ecommerce-product-catalog'), category: 'ic-epc-product-page-parts', icon: 'index-card', attributes: {showAs: {type: 'string', default: 'follow'}, legacyConversion: {type: 'object'}}, supports: {html: false, reusable: false, anchor: true, inserter: !!(config().tabs || window.icEpcTabsConfig)}, edit: TabsEdit, save: () => el(InnerBlocks.Content)});
 wp.blocks.registerBlockType('ic-epc/tab', {apiVersion: 3, title: __('Tab', 'ecommerce-product-catalog'), category: 'ic-epc-product-page-parts', icon: 'index-card', parent: ['ic-epc/tabs'], attributes: {title: {type: 'string', default: ''}, tabId: {type: 'string'}, legacyOrigin: {type: 'object'}}, supports: {html: false, reusable: false, inserter: !!options().unlocked}, edit: TabEdit, save: () => el(InnerBlocks.Content)});
 function pathOf(nodes, id, path = []) { for (let i = 0; i < nodes.length; i++) { const next = path.concat(i); if (nodes[i].clientId === id) { return next; } const found = pathOf(nodes[i].innerBlocks || [], id, next); if (found) { return found; } } return null; }
 function titleOf(block) { const descriptor = (config().partRegistry || []).find(part => block.name === 'ic-epc/part' ? part.id === block.attributes.partId : part.block_name === block.name); return descriptor?.tab_title || descriptor?.label || wp.blocks.getBlockType(block.name)?.title || __('Tab', 'ecommerce-product-catalog'); }
 function convert(block, donor) {
  const extraSlots = donor.children.filter(child => !child.reserved);
  let extraIndex = 0;
  const tabs = block.innerBlocks.map((child, index) => {
   const reserved = child.name === 'ic-epc/description' ? 'epc/description' : child.name === 'ic-epc/attributes' ? 'epc/attributes' : null;
   const proof = reserved ? null : extraSlots[extraIndex++];
   return wp.blocks.createBlock('ic-epc/tab', {title: titleOf(child), tabId: reserved || proof?.tabId || 'custom-' + crypto.randomUUID(), ...(reserved || !proof ? {} : {legacyOrigin: proof.origin})}, [wp.blocks.cloneBlock(child, {}, child.innerBlocks)]);
  });
  const classes = (block.attributes.className || '').split(/\s+/).filter(name => name && name !== 'after-product-details').join(' ');
  return wp.blocks.createBlock('ic-epc/tabs', {legacyConversion: donor.unit, ...(classes ? {className: classes} : {})}, tabs);
 }
 function LegacyNotice({props, BlockEdit}) {
  const [busy, setBusy] = useState(false), [host, setHost] = useState(null);
  const marker = useRef(null);
  const blocks = wp.data.useSelect(select => select('core/block-editor').getBlocks(), []);
  const path = pathOf(blocks, props.clientId), donor = (options().donors || []).find(value => JSON.stringify(value.unit.donorPath) === JSON.stringify(path)) || ((options().donors || []).length === 1 ? options().donors[0] : null);
  const parents = []; let siblings = blocks;
  (path || []).slice(0, -1).forEach(index => { const parent = siblings[index]; parents.push(parent.name); siblings = parent.innerBlocks || []; });
  const eligible = !!(props.isSelected && parents.includes('ic-epc/layout') && !parents.includes('ic-epc/description') && props.attributes.anchor === 'after-product-details' && /(?:^|\s)after-product-details(?:\s|$)/.test(props.attributes.className || '') && donor);
  useLayoutEffect(() => {
   if (!eligible) { return; }
   // Core owns the only block wrapper/ref. Mount the notice inside that native
   // wrapper, so focus belongs to this Group and its toolbar stays above it.
   const target = marker.current?.parentElement?.querySelector('[data-block="' + props.clientId + '"]');
   if (!target) { return; }
   const node = target.ownerDocument.createElement('div');
   node.className = 'ic-epc-legacy-tabs-notice'; target.prepend(node); setHost(node);
   return () => { node.remove(); };
  }, [eligible, props.clientId]);
  const keepSelection = event => {
   event.stopPropagation();
   if (wp.data.select('core/block-editor').getSelectedBlockClientId() !== props.clientId) { wp.data.dispatch('core/block-editor').selectBlock(props.clientId); }
  };
  const notice = eligible && host && createPortal(el('div', {onFocusCapture: keepSelection, onMouseDownCapture: keepSelection}, el(Notice, {status: 'info', isDismissible: false}, __('With Formatted Tabs this section shows as tabs on the product page. Convert it to a Product Tabs block to see and edit the tabs here.', 'ecommerce-product-catalog'), el('div', null, el(Button, {variant: 'primary', disabled: busy, onClick: () => {
   const be = wp.data.select('core/block-editor'), block = be.getBlock(props.clientId);
   // Only the fresh stored slots supplied by the server can fund conversion.
   if (!block) { return; }
   setBusy(true); wp.data.dispatch('core/block-editor').replaceBlock(props.clientId, convert(block, donor));
  }}, __('Convert to Product Tabs', 'ecommerce-product-catalog'))))), host);
  return el(Fragment, null, el('span', {ref: marker, hidden: true}), el(BlockEdit, props), notice);
 }
 wp.hooks.addFilter('editor.BlockEdit', 'ic-epc/legacy-tabs-conversion', BlockEdit => props => props.name === 'core/group' && (config().tabs || window.icEpcTabsConfig) ? el(LegacyNotice, {props, BlockEdit}) : el(BlockEdit, props));
 // Saved required-feature wrappers and inactive extension blocks keep neutral chrome.
 function LockedPart({props}) { const id = 'ic-epc-part-note-' + props.clientId; return el('div', useBlockProps({className: 'ic-epc-locked-part', 'aria-disabled': true, 'aria-describedby': id}), el('strong', null, props.attributes.partLabel || wp.blocks.getBlockType(props.name)?.title), el(LockNote, {id})); }
 wp.hooks.addFilter('editor.BlockEdit', 'ic-epc/locked-tab-parts', BlockEdit => props => !options().unlocked && props.attributes.requiredFeature === 'custom-product-tabs' ? el(LockedPart, {props}) : el(BlockEdit, props));

 function registerFallbacks(raw) {
  const scan = nodes => nodes.forEach(block => {
   if (/^ic-epc\/custom-tab-[a-f0-9]{16}$/.test(block.blockName || '') && block.attrs?.requiredFeature === 'custom-product-tabs' && !wp.blocks.getBlockType(block.blockName) && !(config().partRegistry || []).some(part => part.block_name === block.blockName && part.available)) {
    const attributes = Object.fromEntries(Object.entries(block.attrs).map(([key,value]) => [key, {type: Array.isArray(value) ? 'array' : typeof value === 'object' ? 'object' : typeof value}]));
    wp.blocks.registerBlockType(block.blockName, {apiVersion: 3, title: block.attrs.partLabel || __('Custom Tab', 'ecommerce-product-catalog'), category: 'ic-epc-product-page-parts', attributes, supports: {inserter: false, html: false}, edit: props => el(LockedPart, {props}), save: () => null});
   }
   if (block.blockName !== 'ic-epc/description') { scan(block.innerBlocks || []); }
  });
  if (raw && wp.blockSerializationDefaultParser) { scan(wp.blockSerializationDefaultParser.parse(raw)); }
 }
 window.icEpcProductTabs = {lockedTab, convert, LockNote, titleOf, registerFallbacks, addTabId, newId: () => 'custom-' + crypto.randomUUID()};
})(window.wp);
