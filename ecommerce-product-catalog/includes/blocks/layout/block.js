(function (blocks, element, editor, i18n) {
 'use strict';
 const partName = 'ic-epc/part';

 function usePartDragRegistration(clientId, enabled) {
  const registry = window.wp.data.useRegistry?.();
  element.useEffect(() => {
   if (!enabled || !registry?.subscribe) {
    return;
   }
   const editorStore = registry.select('core/block-editor');
   const blockStore = registry.select('core/blocks');
   const addBlockTypes = registry.dispatch('core/blocks')?.addBlockTypes;
   if (!addBlockTypes || !blockStore?.getBlockType || !editorStore?.getDraggedBlockClientIds ||
       !editorStore.getBlockName || !editorStore.getBlockParents || !editorStore.getBlockRootClientId ||
       !editorStore.canMoveBlocks || !editorStore.getAllowedBlocks || editorStore.getSettings?.()?.isPreviewMode) {
    return;
   }

   let original, temporary;
   function restore() {
    if (temporary && blockStore.getBlockType(partName) === temporary) {
     addBlockTypes(original);
    }
    original = temporary = undefined;
   }
   function update() {
    const dragged = editorStore.getDraggedBlockClientIds();
    if (!dragged.length) {
     restore();
     return;
    }
    if (temporary || !editorStore.canMoveBlocks(dragged)) {
     return;
    }
    const needsRegistration = dragged.some(id => {
     if (editorStore.getBlockName(id) !== partName || !editorStore.getBlockParents(id).includes(clientId)) {
      return false;
     }
     const root = editorStore.getBlockRootClientId(id);
     return !editorStore.getAllowedBlocks(root)?.some(type => type.name === partName);
    });
    const type = needsRegistration ? blockStore.getBlockType(partName) : null;
    if (type?.supports?.inserter === false) {
     // WordPress derives its drag allowlist from the inserter-visible types.
     original = type;
     temporary = {...type, supports: {...type.supports, inserter: true}};
     addBlockTypes(temporary);
    }
   }

   const unsubscribe = registry.subscribe(update, 'core/block-editor');
   update();
   return () => {
    unsubscribe();
    restore();
   };
  }, [registry, clientId, enabled]);
 }

 blocks.registerBlockType('ic-epc/layout', {
  apiVersion: 3, title: i18n.__('Product Layout', 'ecommerce-product-catalog'), category: 'widgets',
  attributes: {schemaVersion: {type: 'number', default: 1}, icEpcPartHistory: {type: 'object'}, lock: {type: 'object', default: {move: true, remove: true}}},
  supports: {inserter: false, html: false, reusable: false, customClassName: false, multiple: false},
  edit: function ({clientId}) {
   const config = window.icEpcFullLayoutConfig || window.icEpcProductLayoutConfig;
   usePartDragRegistration(clientId, !!config);
   const sample = window.wp.data.useSelect(select => window.icEpcProductLayoutConfig ? select('ic-epc/layout-preview')?.getProduct() : null, []);
   const tree = window.wp.data.useSelect(select => select('core/block-editor').getBlocks(clientId), [clientId]);
   const containsTabs = nodes => nodes.some(node => node.name === 'ic-epc/tabs' || (node.name !== 'ic-epc/description' && containsTabs(node.innerBlocks || [])));
   const raw = config?.tabs?.pageTemplate;
   const template = raw === 'sections' && !containsTabs(tree) ? 'boxed' : raw;
   const sampleClasses = sample?.ic_epc_full_layout_state?.canvas_classes;
   const sourceClasses = sampleClasses ? [...new Set((sampleClasses + ' ' + (config?.cleanCanvasClasses || '')).trim().split(/\s+/))].join(' ') : config?.canvasClasses;
   const classes = template ? (sourceClasses || '').split(/\s+/).filter(name => !['boxed','plain','sections','ic-template-sections'].includes(name)).concat(template, template === 'sections' ? 'ic-template-sections' : '').join(' ') : sourceClasses;
   const blockProps = editor.useBlockProps();
   const innerProps = editor.useInnerBlocksProps({className: config ? 'entry-content product-entry entry' : undefined}, {templateLock: false});
   return element.createElement('div', blockProps, config ? element.createElement('article', {id: 'product_page', className: classes}, element.createElement('div', innerProps)) : element.createElement('div', innerProps));
  },
  save: function () { return element.createElement(editor.InnerBlocks.Content); }
 });
 // Neutral storage blocks remain editable in an existing layout source.
 blocks.registerBlockType('ic-epc/part-slot', {
  apiVersion: 3, title: i18n.__('Product part slot', 'ecommerce-product-catalog'), category: 'widgets',
  attributes: {slot: {type: 'string'}}, supports: {inserter: false, html: false, reusable: false},
  edit: function ({clientId, attributes, isSelected}) {
   const cleanSlot = (window.icEpcFullLayoutConfig || window.icEpcProductLayoutConfig)?.cleanCanvas && ['price-area', 'after-price'].includes(attributes.slot);
   const dragging = window.wp.data.useSelect(select => cleanSlot && !!select('core/block-editor').getDraggedBlockClientIds?.()?.length, [cleanSlot]);
   const slotClass = window.wp.data.useSelect(select => {
    const store = select('core/block-editor');
    if (store.getBlockCount(clientId)) {
     return '';
    }
    const empty = 'ic-epc-slot-empty';
    const dragged = store.getDraggedBlockClientIds?.();
    if (!dragged?.length || !store.canMoveBlocks?.(dragged)) {
     return empty;
    }
    const parents = store.getBlockParents(clientId);
    const legal = dragged.every(id => id !== clientId && !parents.includes(id) &&
     store.getBlockRootClientId(id) !== clientId && store.canInsertBlockType(store.getBlockName(id), clientId));
    if (!legal) {
     return empty;
    }
    const available = empty + ' ic-epc-slot-drop-available';
    const point = store.isBlockInsertionPointVisible?.() && store.getBlockInsertionPoint?.();
    return point?.rootClientId === clientId && point.index === 0 ? available + ' ic-epc-slot-drop-target' : available;
   }, [clientId]);
   const blockProps = editor.useBlockProps({
    className: slotClass,
    'data-ic-epc-slot': cleanSlot ? attributes.slot : undefined,
    'data-ic-epc-slot-flow': cleanSlot && !isSelected && !dragging ? 'transparent' : undefined
   });
   const options = slotClass ? {templateLock: false, renderAppender: false} : {templateLock: false};
   return element.createElement('div', editor.useInnerBlocksProps(blockProps, options));
  },
  save: function () { return element.createElement(editor.InnerBlocks.Content); }
 });
 blocks.registerBlockType(partName, {
  apiVersion: 3, title: i18n.__('Product part', 'ecommerce-product-catalog'), category: 'widgets',
  usesContext: ['postId', 'postType'],
  attributes: {requiredFeature: {type: 'string'}, partId: {type: 'string'}, partLabel: {type: 'string'}, extensionName: {type: 'string'}, blockName: {type: 'string'}, partAttributes: {type: 'object'}, ic_context_id: {type: 'number'}},
  supports: {inserter: false, html: false, reusable: false},
  edit: function (props) { return element.createElement('p', editor.useBlockProps(), props.attributes.partLabel || i18n.__('Product part', 'ecommerce-product-catalog')); },
  save: function () { return element.createElement(editor.InnerBlocks.Content); }
 });
})(window.wp.blocks, window.wp.element, window.wp.blockEditor, window.wp.i18n);
