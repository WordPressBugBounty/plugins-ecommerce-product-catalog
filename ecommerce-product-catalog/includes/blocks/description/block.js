(function (blocks, element, blockEditor, i18n) {
 'use strict';
 const full = !!window.icEpcFullDescription, el = element.createElement;
 blocks.registerBlockType('ic-epc/description', {
  apiVersion: 3,
  title: full ? i18n.__('Product Description', 'ecommerce-product-catalog') : i18n.__('Description', 'ecommerce-product-catalog'),
  category: full ? 'ic-epc-product-page-parts' : 'widgets',
  supports: {inserter: false, multiple: !full, html: false, reusable: false, customClassName: false, __experimentalSlashInserter: true},
  edit: function (props) {
   const input = element.useRef(null);
   const [slashQuery, setSlashQuery] = element.useState('');
   const children = window.wp.data.useSelect(select => select('core/block-editor').getBlocks(props.clientId), [props.clientId]);
   const source = !!window.icEpcProductLayoutConfig || window.wp.data.select('core/editor')?.getCurrentPostType() === 'ic_epc_layout';
   const product = window.wp.data.useSelect(select => window.icEpcProductLayoutConfig && select('ic-epc/layout-preview') ? select('ic-epc/layout-preview').getProduct() : null, []);
   const active = !source && full && window.icEpcFullLayout && window.icEpcFullLayout.isVirtual();
   const empty = active && !children.length;
   const policy = i18n.__("Shows and edits this product's description. Every layout has one; you can move it but not remove it.", 'ecommerce-product-catalog');
   const focusPromptOnClick = event => {
    if (!event.defaultPrevented && event.currentTarget.contains(event.target) && !event.target.closest('.ic-epc-description-appender')) {
     event.preventDefault();
     input.current?.focus();
    }
   };
   const focusPromptOnEnter = event => {
    if (event.target !== event.currentTarget || event.key !== 'Enter' || event.defaultPrevented || event.nativeEvent.isComposing || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey) {
     return;
    }
    // Handle wrapper activation before the editor's bubbling listener inserts a block.
    event.preventDefault();
    input.current?.focus();
   };
   const keepSlashFocus = event => {
    // The suggestion popup can live outside the editor iframe. Keep the
    // insertion point until the suggestion's click runs its native handler.
    if (slashQuery && event.button === 0 && event.target.closest('.components-autocomplete__results [role="option"]')) {
     event.preventDefault();
    }
   };
   const insert = (newBlocks, select = true) => {
    window.wp.data.dispatch('core/block-editor').insertBlocks(newBlocks, 0, props.clientId, select, -1);
    setSlashQuery('');
   };
   const insertParagraph = (value, select) => insert(blocks.createBlock('core/paragraph', {content: value}), select);
   const change = value => {
    const text = value.replace(/<[^>]*>/g, '').replace(/&nbsp;/g, ' ');
    if (!text.trim()) {
     setSlashQuery('');
     return;
    }
    // Let RichText's native slash completer handle the query before inserting a child.
    if (text === '/' || (slashQuery && /^\/(?=\S).{1,50}$/.test(text) && !/\s{2}$/.test(text))) {
     setSlashQuery(value);
     return;
    }
    insertParagraph(value);
   };
   const appender = empty && el(blockEditor.RichText, {
    ref: input,
    tagName: 'p',
    className: 'ic-epc-description-appender',
    value: slashQuery,
    placeholder: i18n.__('Type / to choose a block'),
    onChange: change,
    onReplace: replacement => insert(replacement.flat()),
    onBlur: event => {
     if (slashQuery && !event.relatedTarget?.closest('.components-autocomplete__results')) {
      insertParagraph(slashQuery, false);
     }
    },
    onKeyDown: event => {
     if (slashQuery && !event.defaultPrevented && event.key === 'Enter' && !event.nativeEvent.isComposing) {
      event.preventDefault();
      insertParagraph(slashQuery);
     }
    }
   });
   return el(element.Fragment, null,
    active && el(blockEditor.InspectorControls, null, el(wp.components.PanelBody, {title: i18n.__('Product Description', 'ecommerce-product-catalog')}, el('p', null, policy))),
    el('div', blockEditor.useBlockProps({
     className: active || source ? 'ic-epc-editor-description' : undefined,
     onClick: empty ? focusPromptOnClick : undefined,
     onKeyDownCapture: empty ? focusPromptOnEnter : undefined,
     onMouseDownCapture: empty ? keepSlashFocus : undefined,
     tabIndex: active ? 0 : undefined
    }),
     empty && el('div', {className: 'ic-epc-description-heading'}, i18n.__('Product Description', 'ecommerce-product-catalog')),
     source ? el('div', {className: 'ic-epc-source-description', inert: ''}, el('div', {className: 'ic-epc-description-heading'}, i18n.__('Product Description', 'ecommerce-product-catalog')), product && product.content && product.content.raw ? el(element.RawHTML, null, product.content.raw) : el('p', null, i18n.__("Each product's own description appears here.", 'ecommerce-product-catalog'))) : el(element.Fragment, null, appender, el(blockEditor.InnerBlocks, empty ? {renderAppender: false} : undefined))));
  },
  save: function () { return el(blockEditor.InnerBlocks.Content); }
 });
})(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.i18n);
