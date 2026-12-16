(function (blocks, element, blockEditor, i18n) {
 'use strict';
 const full = !!window.icEpcFullDescription, el = element.createElement;
 blocks.registerBlockType('ic-epc/description', {
  apiVersion: 3,
  title: full ? i18n.__('Product Description', 'ecommerce-product-catalog') : i18n.__('Description', 'ecommerce-product-catalog'),
  category: full ? 'ic-epc-product-page-parts' : 'widgets',
  supports: {inserter: false, multiple: !full, html: false, reusable: false, customClassName: false},
  edit: function (props) {
   const [starting, setStarting] = element.useState(false), input = element.useRef(null);
   const children = window.wp.data.useSelect(select => select('core/block-editor').getBlocks(props.clientId), [props.clientId]);
   element.useEffect(() => { if (!props.isSelected) { setStarting(false); } }, [props.isSelected]);
   element.useEffect(() => { if (starting) { input.current?.focus(); } }, [starting]);
   const source = !!window.icEpcProductLayoutConfig || window.wp.data.select('core/editor')?.getCurrentPostType() === 'ic_epc_layout';
   const product = window.wp.data.useSelect(select => window.icEpcProductLayoutConfig && select('ic-epc/layout-preview') ? select('ic-epc/layout-preview').getProduct() : null, []);
   const active = !source && full && window.icEpcFullLayout && window.icEpcFullLayout.isVirtual();
   const policy = i18n.__("Shows and edits this product's description. Every layout has one; you can move it but not remove it.", 'ecommerce-product-catalog');
   const begin = event => { if (active && !children.length && (!event.key || event.key === 'Enter')) { event.preventDefault(); setStarting(true); } };
   return el(element.Fragment, null,
    active && el(blockEditor.InspectorControls, null, el(wp.components.PanelBody, {title: i18n.__('Product Description', 'ecommerce-product-catalog')}, el('p', null, policy))),
    el('div', blockEditor.useBlockProps({className: active || source ? 'ic-epc-editor-description' : undefined, onClick: begin, onKeyDown: begin, tabIndex: active ? 0 : undefined}),
     active && !children.length && el('div', {className: 'ic-epc-description-heading'}, i18n.__('Product Description', 'ecommerce-product-catalog')),
     source ? el('div', {className: 'ic-epc-source-description', inert: ''}, el('div', {className: 'ic-epc-description-heading'}, i18n.__('Product Description', 'ecommerce-product-catalog')), product && product.content && product.content.raw ? el(element.RawHTML, null, product.content.raw) : el('p', null, i18n.__("Each product's own description appears here.", 'ecommerce-product-catalog'))) : el(element.Fragment, null, active && !children.length && el(blockEditor.RichText, {ref: input, tagName: 'p', className: 'ic-epc-description-appender', value: '', placeholder: i18n.__('Type / to choose a block'), onFocus: () => setStarting(true), onChange: value => { if (!value.replace(/<[^>]*>/g, '').trim()) { return; } const paragraph = blocks.createBlock('core/paragraph', {content: value}); window.wp.data.dispatch('core/block-editor').insertBlocks(paragraph, 0, props.clientId, true, -1); setStarting(false); }}), el(blockEditor.InnerBlocks))));
  },
  save: function () { return el(blockEditor.InnerBlocks.Content); }
 });
})(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.i18n);
