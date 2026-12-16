(function (root) {
 'use strict';
 var defaults = {'ic-epc/layout': {schemaVersion: 1, lock: {move: true, remove: true}}, 'core/columns': {isStackedOnMobile: true}, 'ic-epc/tabs': {showAs: 'follow'}, 'ic-epc/tab': {title: ''}};
 function bytes(text) { return new TextEncoder().encode(text); }
 function compareKeys(a, b) { var x = bytes(a), y = bytes(b); for (var i = 0; i < Math.min(x.length, y.length); i++) { if (x[i] !== y[i]) { return x[i] - y[i]; } } return x.length - y.length; }
 function stringify(value) {
  if (Array.isArray(value)) { return '[' + value.map(stringify).join(',') + ']'; }
  if (value && typeof value === 'object') { return '{' + Object.keys(value).sort(compareKeys).map(function (key) { return JSON.stringify(key) + ':' + stringify(value[key]); }).join(',') + '}'; }
  return JSON.stringify(value);
 }
 function previewKeys(name) {
  var keys = name && name.indexOf('ic-epc/') === 0 ? ['icEpcPreviewProductId', 'icEpcContext', 'previewProductId', 'selectedProduct', 'ic_context_id', 'ic_context_post_type', 'previewProduct'] : [];
  var parts = ['ic-epc/name', 'ic-epc/image-gallery', 'ic-epc/short-description', 'ic-price-field/ic-price-table', 'ic-epc/variations', 'ic-epc/sku', 'ic-epc/mpn', 'ic-epc/size', 'ic-epc/weight', 'ic-epc/shipping', 'ic-epc/external-button', 'ic-epc/attributes', 'ic-epc/comparison', 'ic-epc/quote-action', 'ic-epc/related-categories', 'ic-epc/return-to-products'];
  if (parts.indexOf(name) !== -1) { keys = keys.concat(['selectedProduct', 'ic_context_id', 'ic_context_post_type', 'previewProduct', 'previewProductId', 'productSearch', 'metaField', 'image', 'imageId', 'imageUrl', 'title', 'price', 'shortDescription']); }
  return keys;
 }
 function node(block) {
  var name = block.blockName || null;
  var attrs = Object.assign({}, defaults[name] || {}, block.attrs || {});
  ['clientId', 'isValid', 'validationIssues', '__internalWidgetId'].forEach(function (key) { delete attrs[key]; });
  previewKeys(name).forEach(function (key) { delete attrs[key]; });
  if (attrs.icEpcPartHistory && typeof attrs.icEpcPartHistory === 'object') {
   var history = attrs.icEpcPartHistory;
   if (history.removed && history.removed.length) { attrs.icEpcPartHistory = {version: history.version || 1, removed: Array.from(new Set(history.removed)).sort(compareKeys)}; }
   else { delete attrs.icEpcPartHistory; }
  }
  var html = block.innerHTML || '', content = block.innerContent || [];
  // Native root serialization adds formatting around children; authored HTML stays exact.
  if (['ic-epc/layout','ic-epc/tabs','ic-epc/tab'].includes(name) && html.trim() === '') {
   html = '';
   content = content.filter(function (piece) { return piece === null || piece.trim() !== ''; });
  }
  return {name: name, attributes: attrs, children: name === 'ic-epc/description' ? [] : (block.innerBlocks || []).map(node), html: name === 'ic-epc/description' ? '' : html, content: name === 'ic-epc/description' ? [] : content};
 }
 function canonicalize(blocks) {
  if (typeof blocks === 'string') { blocks = root.wp.blockSerializationDefaultParser.parse(blocks); }
  var tree = blocks.filter(function (block) { return block.blockName || (block.innerHTML || '').trim() !== ''; }).map(node);
  var canonical = stringify({version: 1, blocks: tree}), value = 2166136261;
  bytes(canonical).forEach(function (octet) { value = Math.imul(value ^ octet, 16777619) >>> 0; });
  return {canonical: canonical, fingerprint: 'v1:' + value.toString(16).padStart(8, '0')};
 }
 function compare(candidate, inherited, override) {
  var value = canonicalize(candidate);
  return {inherited_equal: value.canonical === canonicalize(inherited).canonical, override_equal: override !== null && override !== undefined && value.canonical === canonicalize(override).canonical, fingerprint: value.fingerprint};
 }
 root.icEpcLayoutCanonicalizer = {version: 1, defaults: defaults, canonicalize: canonicalize, fromEditor: function (blocks) { return canonicalize(root.wp.blocks.serialize(blocks)); }, compare: compare};
})(typeof window === 'undefined' ? globalThis : window);
