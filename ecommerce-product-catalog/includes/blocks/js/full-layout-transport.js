/* Native entity representation for the combined product editor. */
(function (wp, config) {
 'use strict';
 if (!config) { return; }
 const KEY = 'ic-epc/full-layout-transport', ENABLED = '_ic_epc_full_layout_enabled', OVERRIDE = '_ic_epc_product_layout';
 const ROOT = 'ic-epc/layout', DESCRIPTION = 'ic-epc/description';
 const {__} = wp.i18n;
 let baseline = {editor: config.editor, state: config.state.layered, description: config.description};
 let status = {valid: true, pending: false, error: null, previewGeneration: 0}, queue = Promise.resolve(), sequence = 0;
 let representationError = null, handledRecoveryNotice = null;
 const listeners = new Set();
 const clone = value => JSON.parse(JSON.stringify(value));
 // Inline meta the REST pair cannot write (no module normalizer) is saved by the
 // module's own box saver, so it is no evidence of the pair's outcome.
 const INLINE_META = ['_sku','_mpn','_price','_size_length','_size_width','_size_height','_weight'];
 const pairOwned = key => config.inlineWritable?.[key] !== false;
 const parse = raw => wp.blockSerializationDefaultParser.parse(raw);
 const walk = nodes => nodes.flatMap(node => [node].concat(walk(node.innerBlocks || [])));
 function rawSerialize(node) {
  if (!node.blockName) { return node.innerHTML || ''; }
  const name = node.blockName.replace(/^core\//, ''), attrs = node.attrs || {};
  const attributes = Object.keys(attrs).length ? ' ' + JSON.stringify(attrs).replace(/--/g, '\\u002d\\u002d').replace(/</g, '\\u003c').replace(/>/g, '\\u003e').replace(/&/g, '\\u0026') : '';
  let index = 0;
  const body = (node.innerContent || []).map(piece => piece === null ? rawSerialize(node.innerBlocks[index++]) : piece).join('');
  return body ? '<!-- wp:' + name + attributes + ' -->' + body + '<!-- /wp:' + name + ' -->' : '<!-- wp:' + name + attributes + ' /-->';
 }
 const serialize = nodes => nodes.map(rawSerialize).join('');
 function syntax(raw) {
  const tokens = /<!--\s*(\/?)wp:([a-z0-9_\/-]+)(\s+(?:\{[\s\S]*?\})\s*)?\s*(\/?)-->/g;
  let found, end = 0; const stack = [];
  while ((found = tokens.exec(raw))) {
   if (/<!--\s*\/?wp:/.test(raw.slice(end, found.index))) { throw new Error('syntax'); }
   if (found[1]) { if (found[3] || found[4] || stack.pop() !== found[2]) { throw new Error('syntax'); } }
   else {
    if (found[3]) { const attrs = JSON.parse(found[3]); if (!attrs || Array.isArray(attrs) || typeof attrs !== 'object') { throw new Error('syntax'); } }
    if (!found[4]) { stack.push(found[2]); }
   }
   end = tokens.lastIndex;
  }
  if (stack.length || /<!--\s*\/?wp:/.test(raw.slice(end))) { throw new Error('syntax'); }
 }
 function validate(raw) {
  if (typeof raw !== 'string') { throw new Error('representation'); }
  syntax(raw);
  const nodes = parse(raw).filter(node => node.blockName || (node.innerHTML || '').trim());
  if (nodes.length !== 1 || nodes[0].blockName !== ROOT) { throw new Error('root'); }
  const root = nodes[0], all = walk(nodes), descriptions = all.filter(node => node.blockName === DESCRIPTION);
  if (all.filter(node => node.blockName === ROOT).length !== 1 || (root.attrs.schemaVersion === undefined ? 1 : root.attrs.schemaVersion) !== 1) { throw new Error('root'); }
  const lock = root.attrs.lock || {move: true, remove: true};
  if (lock.move !== true || lock.remove !== true) { throw new Error('root'); }
  if (!descriptions.length) { throw new Error('description_missing'); }
  if (descriptions.length !== 1) { throw new Error('description'); }
  const description = descriptions[0];
  if (!description.attrs.lock || description.attrs.lock.remove !== true || description.attrs.lock.move || description.attrs.icEpcPartHistory || walk(description.innerBlocks || []).some(node => [ROOT, DESCRIPTION].includes(node.blockName))) { throw new Error('description'); }
  if (root.attrs.icEpcPartHistory) {
   const h = root.attrs.icEpcPartHistory;
   if (h.version !== 1 || Object.keys(h).some(key => !['version','seen','removed','dismissed'].includes(key)) || ['seen','removed','dismissed'].some(key => !Array.isArray(h[key]) || h[key].some(id => typeof id !== 'string' || !id))) { throw new Error('history'); }
  }
  return {nodes, root, description};
 }
 function merge(layout, description) {
  const tree = validate(layout), node = tree.description;
  // Bare classic HTML is not an inner block until it has a delimiter. Keep
  // it in an explicit native HTML child so Description's InnerBlocks.Content
  // validates and survives a serialize/parse/save cycle without losing text.
  node.innerBlocks = parse(description).map(child => !child.blockName && (child.innerHTML || '').trim() ? {...child, blockName: 'core/html'} : child);
  node.innerHTML = ''; node.innerContent = node.innerBlocks.map(() => null);
  return serialize(tree.nodes);
 }
 function clearPreview(nodes) {
  const parts = (config.partRegistry || []).map(part => part.block_name);
  walk(nodes).forEach(node => {
   const attrs = node.attrs || {};
   ['clientId','isValid','validationIssues','__internalWidgetId'].forEach(key => delete attrs[key]);
   let keys = node.blockName && node.blockName.startsWith('ic-epc/') ? ['icEpcPreviewProductId','icEpcContext','previewProductId','selectedProduct','ic_context_id','ic_context_post_type','previewProduct'] : [];
   if (parts.includes(node.blockName)) { keys = keys.concat(['selectedProduct','ic_context_id','ic_context_post_type','previewProduct','previewProductId','productSearch','metaField','image','imageId','imageUrl','title','price','shortDescription']); }
   keys.forEach(key => delete attrs[key]);
  });
 }
 const findEditorDescription = blocks => blocks.flatMap(block => (block.name === DESCRIPTION ? [block] : findEditorDescription(block.innerBlocks || [])));
 function initializedDescription(description) {
  const tree = wp.blocks.parse(merge(baseline.editor.layout, description));
  const node = findEditorDescription(tree)[0];
  return node ? wp.blocks.serialize(node.innerBlocks) : '';
 }
 function split(raw) {
  const tree = validate(raw), node = tree.description;
  let description = wp.blocks.serialize(wp.blocks.parse(serialize(node.innerBlocks || [])));
  // Core normalizes serialization at initialization; retain the canonical bytes
  // when no child edit occurred, including classic HTML and empty descriptions.
  const normalized = wp.blocks.serialize(wp.blocks.parse(description));
  if (normalized === initializedDescription(baseline.description)) { description = baseline.description; }
  return {description, layout: strip(tree)};
 }
 function strip(tree) {
  tree.description.innerBlocks = []; tree.description.innerHTML = ''; tree.description.innerContent = [];
  tree.root.attrs.schemaVersion = 1; tree.root.attrs.lock = {move: true, remove: true};
  clearPreview(tree.nodes); return serialize(tree.nodes);
 }
 const normalizedLayouts = new Map();
 function normalizeLayout(layout) {
  if (!normalizedLayouts.has(layout)) { normalizedLayouts.set(layout, strip(validate(wp.blocks.serialize(wp.blocks.parse(layout))))); }
  return normalizedLayouts.get(layout);
 }
 function defaultDescriptor() {
  return {source: baseline.state?.inherited_source || (baseline.state?.source === 'override' ? 'default' : baseline.state?.source), source_id: baseline.state?.inherited_source_id, inherited_layout: baseline.editor.inherited_layout, source_generation: baseline.state?.source_generation, copy: null};
 }
 // Extensions may replace the inherited layout for the edited (unsaved) product state.
 function inherited() {
  const fallback = defaultDescriptor();
  if (!wp.hooks?.applyFilters) { return fallback; }
  const meta = wp.data.select('core/editor')?.getEditedPostAttribute('meta') || {};
  const descriptor = wp.hooks.applyFilters('ic.epc.productLayout.inherited', fallback, {productId: config.id, meta, baseline});
  return descriptor && typeof descriptor.inherited_layout === 'string' && typeof descriptor.source_generation === 'string' ? descriptor : fallback;
 }
 function compare(layout) {
  // Native serializers add their own formatting inside known containers. Compare
  // with that initialized representation; retain exact stored bytes for keep.
  const inheritedLayout = inherited().inherited_layout;
  const raw = window.icEpcLayoutCanonicalizer.compare(layout, inheritedLayout, baseline.editor.saved_override);
  const normalized = window.icEpcLayoutCanonicalizer.compare(layout, normalizeLayout(inheritedLayout), baseline.editor.saved_override === null ? null : normalizeLayout(baseline.editor.saved_override));
  return {inherited_equal: raw.inherited_equal || normalized.inherited_equal, override_equal: raw.override_equal || normalized.override_equal, fingerprint: raw.fingerprint};
 }
 function currentRaw() { return wp.data.select('core/editor').getEditedPostContent(); }
 function virtual() { return /<!--\s*wp:ic-epc\/layout(?:\s|\/|-->)/.test(currentRaw() || ''); }
 function effectiveEnabled() {
  const meta = wp.data.select('core/editor').getEditedPostAttribute('meta') || {};
  return Object.prototype.hasOwnProperty.call(meta, ENABLED) ? !!meta[ENABLED] : baseline.editor.enabled || config.autoDraft;
 }
 function getEditedDescription() {
  if (virtual()) { return split(currentRaw()).description; }
  if (effectiveEnabled()) { throw new Error('description_missing'); }
  return currentRaw();
 }
 function getRecoveryDescription() {
  try { return getEditedDescription(); } catch (error) {
   const descriptions = walk(parse(currentRaw())).filter(node => node.blockName === DESCRIPTION);
   return descriptions.length === 1 ? serialize(descriptions[0].innerBlocks || []) : baseline.description;
  }
 }
 function setStatus(update) {
  status = Object.assign({}, status, update); listeners.forEach(listener => listener(status));
 }
 function errorMessage(error) {
  if (error?.code === 'ic_epc_inline_price' || error?.code === 'ic_epc_inline_provider' && Number(error?.status || error?.data?.status) !== 409) { return __("The product couldn't be saved, so nothing was changed. Check the highlighted field and click Update again.", 'ecommerce-product-catalog'); }
  if (error?.code === 'ic_epc_inline_image') { return __('The selected image is no longer in the media library. Choose another image, then click Update.', 'ecommerce-product-catalog'); }
  if (error && error.message === 'description_missing') { return __('This layout has no Product Description block. Undo the last change or reset to the default layout, then click Update.', 'ecommerce-product-catalog'); }
  if (error && (Number(error.status || error.data?.status) === 409 || /conflict|locked/.test(error.code || ''))) { return __("This product was changed by someone else since you opened it. Reload the editor and try again. Your changes weren't saved.", 'ecommerce-product-catalog'); }
  return __("The product couldn't be saved, so nothing was changed. Try Update again.", 'ecommerce-product-catalog');
 }
 function lock(error) {
  setStatus({valid: false, error}); wp.data.dispatch('core/editor').lockPostSaving(KEY);
  wp.data.dispatch('core/notices').createErrorNotice(errorMessage(error), {id: KEY, isDismissible: false});
 }
 function unlock() {
  if (!status.valid) { wp.data.dispatch('core/editor').unlockPostSaving(KEY); wp.data.dispatch('core/notices').removeNotice(KEY); }
  setStatus({valid: true, error: null});
 }
 function deduplicateRecoveryNotice(editor) {
  const match = handledRecoveryNotice;
  if (!match) { return; }
  if (!editor.isSavingPost()) {
   // Core finishes the save before dispatching its notice in the same turn.
   queueMicrotask(() => { if (handledRecoveryNotice === match) { handledRecoveryNotice = null; } });
  }
  const notices = wp.data.select('core/notices').getNotices?.() || [];
  const native = notices.find(item => item.id === 'editor-save' && item.status === 'error');
  if (!native || native === match.previous) { return; }
  handledRecoveryNotice = null;
  const {message, nativeMessage, conflict} = match;
  const matchesNative = typeof native.content === 'string' && (native.content === nativeMessage || native.content.endsWith(' ' + nativeMessage));
  const matchesGeneric = conflict && [
   __('Updating failed. Keep this page open and try updating again.'),
   __('Publishing failed. Keep this page open and try publishing again.'),
   __('Scheduling failed. Keep this page open and try scheduling again.')
  ].includes(native.content);
  if ((matchesNative || matchesGeneric) && notices.some(item => item.id === KEY && item.content === message)) {
   wp.data.dispatch('core/notices').removeNotice('editor-save');
  }
 }
 function route(options) {
  const input = options.path || options.url;
  if (!input) { return null; }
  let url;
  try { url = new URL(input, location.origin); } catch (e) { return null; }
  if (url.origin !== location.origin) { return null; }
  let path = options.path ? url.pathname : url.searchParams.get('rest_route') || url.pathname.replace(new URL(wpApiSettings.root).pathname.replace(/\/$/, ''), '');
  path = path.replace(/\/$/, '');
  if (path === '/batch/v1') { return {batch: true, url}; }
  if (path === config.path) { return {kind: 'product', url, path}; }
  if (path === config.path + '/autosaves') { return {kind: 'autosave', collection: true, url, path}; }
  const match = path.match(/\/(autosaves|revisions)\/([1-9][0-9]*)$/);
  if (match && path.slice(0, match.index) === config.path) { return {kind: match[1] === 'autosaves' ? 'autosave' : 'revision', entity: Number(match[2]), url, path}; }
  return null;
 }
 function prepare(options, context) {
  const request = Object.assign({}, options), mutation = !['GET','HEAD','OPTIONS'].includes((request.method || 'GET').toUpperCase());
  request.headers = Object.assign({}, request.headers || {}, {'X-IC-EPC-Layout-Editor': String(config.id), 'X-WP-Nonce': config.nonce});
  const url = context.url;
  const fields = url.searchParams.get('_fields') || request.data && request.data._fields;
  if (fields) {
   const minimum = ['id','content.raw','excerpt.raw','meta','ic_epc_inline_providers','featured_media','ic_epc_full_layout_state','ic_epc_full_layout_editor'];
   url.searchParams.set('_fields', [...new Set(String(fields).split(',').concat(minimum))].join(','));
  }
  if (!mutation) { url.searchParams.set('context', 'edit'); }
  if (request.path) { request.path = context.path + url.search; } else { request.url = url.href; }
  if (!mutation) { return {request, mutation}; }
  if (request.body !== undefined || request.data !== undefined && (!request.data || typeof request.data !== 'object' || Array.isArray(request.data))) { throw new Error('representation'); }
  const flushed = window.icEpcFullLayout?.flushBoxAdapters?.() || {};
  const data = Object.assign({}, request.data || {}, flushed), editor = wp.data.select('core/editor');
  const raw = typeof data.content === 'string' ? data.content : data.content && typeof data.content.raw === 'string' ? data.content.raw : currentRaw();
  const isVirtual = /<!--\s*wp:ic-epc\/layout(?:\s|\/|-->)/.test(raw || '');
  let pair;
  if (isVirtual) { pair = split(raw); }
  else if (virtual()) { throw new Error('representation'); }
  else { pair = {description: raw, layout: baseline.editor.layout}; }
  const meta = Object.assign({}, request.data?.meta || {}, flushed.meta || {});
  const editedMeta = editor.getEditedPostAttribute('meta') || {};
  const enabled = Object.prototype.hasOwnProperty.call(meta, ENABLED) ? !!meta[ENABLED] : Object.prototype.hasOwnProperty.call(editedMeta, ENABLED) ? !!editedMeta[ENABLED] : baseline.editor.enabled || config.autoDraft;
  const comparison = compare(pair.layout);
  let operation = comparison.inherited_equal ? (baseline.editor.saved_override !== null ? 'reset' : 'keep') : comparison.override_equal ? 'keep' : 'set';
  // Turning off keeps the exact previous override, including unsaved edits to the canvas.
  if (!enabled) { operation = 'keep'; }
  [ENABLED, OVERRIDE, '_ic_epc_full_layout','_ic_epc_full_layout_version','_ic_epc_full_layout_original','_ic_epc_full_layout_archives'].forEach(key => delete meta[key]);
  const enabledOperation = enabled === baseline.editor.enabled ? 'keep' : enabled ? 'enable' : 'disable';
  if (enabledOperation !== 'keep') { meta[ENABLED] = enabled; }
  if (operation === 'set') { meta[OVERRIDE] = pair.layout; }
  data.content = pair.description; data.meta = meta;
  // Native autosave bodies may omit featured_media. Read the same entity value
  // as the core Product Image panel, without adding it to layout serialization.
  const image = Number(Object.prototype.hasOwnProperty.call(data, 'featured_media') ? data.featured_media : editor.getEditedPostAttribute('featured_media') ?? baseline.editor.featured_media ?? 0);
  const excerptValue = editor.getEditedPostAttribute('excerpt');
  const excerpt = typeof data.excerpt === 'string' ? data.excerpt : data.excerpt?.raw ?? (typeof excerptValue === 'string' ? excerptValue : excerptValue?.raw ?? baseline.editor.excerpt ?? '');
  const inlineMeta = {};
  if (enabled || baseline.editor.enabled) {
   data.featured_media = image; data.excerpt = excerpt; delete meta._thumbnail_id;
   ['_sku','_mpn','_price','_size_length','_size_width','_size_height','_weight'].forEach(key => { inlineMeta[key] = String(Object.prototype.hasOwnProperty.call(meta, key) ? meta[key] : editedMeta[key] ?? baseline.editor.inline_meta?.[key] ?? ''); meta[key] = inlineMeta[key]; });
  }
  if (enabled || baseline.editor.enabled) {
   data.ic_epc_inline_price_format = 'locale';
   const providers = clone(data.ic_epc_inline_providers || editor.getEditedPostAttribute('ic_epc_inline_providers') || {});
   Object.values(providers).forEach(provider => { const expected = {}; Object.keys(provider.changes || {}).forEach(field => { expected[field] = provider.expected?.[field]; }); provider.expected = expected; });
   data.ic_epc_inline_providers = providers;
  }
  data.ic_epc_layout_save = {version: 1, expected_state: baseline.state.state_token, source_generation: inherited().source_generation, layout_operation: operation, enabled_operation: enabledOperation};
  // Metadata-only edits need not create the entity's transient blocks field.
  // Keep the loaded native tree too, rather than remounting every SSR part.
  const currentBlocks = wp.data.select('core').getEditedEntityRecord('postType', config.type, config.id).blocks || wp.data.select('core/block-editor').getBlocks?.();
  const persistedBlocks = currentBlocks && currentRaw() === raw ? currentBlocks : undefined;
  // Tell native receiveEntityRecords which transient tree this request saved.
  // The actual wire body remains canonical and contains no blocks property.
  if (persistedBlocks && options.data) { options.data.blocks = persistedBlocks; }
  delete data.blocks;
  request.data = data;
  return {request, mutation, pair, enabled, image, excerpt, inlineMeta, operation, enabledOperation, blocks: persistedBlocks, sequence: ++sequence};
 }
 function complete(data, context) {
  if (context.sequence !== undefined && context.sequence !== sequence) { throw new Error('stale_response'); }
  if (!data || !data.content || typeof data.content.raw !== 'string' || !data.ic_epc_full_layout_editor || !data.ic_epc_full_layout_state || !data.ic_epc_full_layout_state.layered) { throw new Error('representation'); }
  const transport = data.ic_epc_full_layout_editor, state = data.ic_epc_full_layout_state.layered;
  if (transport.version !== 1 || transport.product_id !== config.id || transport.entity_id !== data.id || (context.kind === 'product' && data.id !== config.id) || context.entity && data.id !== context.entity) { throw new Error('representation'); }
  validate(transport.layout); validate(transport.inherited_layout);
  const result = clone(data), description = data.content.raw;
  if (transport.entity_kind === 'autosave') { result.ic_epc_inline_providers = wp.data.select('core/editor').getEditedPostAttribute('ic_epc_inline_providers'); }
  if (result.meta) { delete result.meta[OVERRIDE]; }
  const alreadyMerged = /<!--\s*wp:ic-epc\/layout(?:\s|\/|-->)/.test(description);
  if (transport.enabled || (config.autoDraft && !context.mutation) || context.kind !== 'product' && virtual()) {
   result.content.raw = alreadyMerged ? description : merge(transport.layout, description);
  }
  if (transport.entity_kind === 'product' && context.mutation) {
   const parsed = wp.blocks.parse(result.content.raw);
   result.blocks = context.blocks && wp.blocks.serialize(context.blocks) === wp.blocks.serialize(parsed) ? context.blocks : parsed;
  }
  if (transport.entity_kind === 'product' && (!context.sequence || context.sequence === sequence)) {
   const canonical = alreadyMerged ? split(description).description : description;
   baseline = {editor: transport, state, description: canonical};
   if (context.mutation) { config.autoDraft = false; }
   setStatus({});
  }
  return result;
 }
 async function mapResponse(response, context, next, request) {
  const isResponse = typeof Response !== 'undefined' && response instanceof Response;
  let body = isResponse ? await response.clone().json() : response;
  if (isResponse && !response.ok) { throw Object.assign(body, {status: response.status}); }
  const map = value => Array.isArray(value) ? value.map(item => complete(item, context)) : complete(value, context);
  try { body = map(body); }
  catch (error) {
   representationError = error; lock(error);
   if (context.readback) { throw error; }
   const path = context.path + '?context=edit&_ic_epc_layout_readback=1';
   const fresh = await next({path, __icEpcTransportMapped: true, parse: isResponse ? false : undefined, headers: {'X-IC-EPC-Layout-Editor': String(config.id), 'X-WP-Nonce': config.nonce}});
   return mapResponse(fresh, Object.assign({}, context, {readback: true, sequence}), next, request);
  }
  representationError = null;
  if (!isResponse) { return body; }
  const headers = new Headers(response.headers); headers.delete('content-length'); headers.delete('content-encoding');
  return new Response(JSON.stringify(body), {status: response.status, statusText: response.statusText, headers});
 }
 async function recover(error, prepared, context, next) {
  // A definite HTTP rejection is not an ambiguous completion.
  if (error && error.data && error.data.status || error && error.status) { throw error; }
  const fresh = await next({path: config.path + '?context=edit', __icEpcTransportMapped: true, headers: {'X-IC-EPC-Layout-Editor': String(config.id), 'X-WP-Nonce': config.nonce}});
  const value = fresh instanceof Response ? await fresh.clone().json() : fresh;
  const transport = value && value.ic_epc_full_layout_editor;
  const intendedOverride = prepared.operation === 'set' ? prepared.pair.layout : prepared.operation === 'reset' ? null : baseline.editor.saved_override;
  if (!transport || value.content.raw !== prepared.pair.description || transport.enabled !== prepared.enabled || Number(transport.featured_media || 0) !== prepared.image || transport.excerpt !== prepared.excerpt || INLINE_META.some(key => pairOwned(key) && transport.inline_meta?.[key] !== prepared.inlineMeta[key]) || (intendedOverride === null ? transport.saved_override !== null : transport.saved_override === null || !window.icEpcLayoutCanonicalizer.compare(transport.saved_override, intendedOverride, null).inherited_equal)) { throw error; }
  return mapResponse(fresh, context, next, prepared.request);
 }
 function refusedAutosave(error, context, prepared) {
  const httpStatus = Number(error && (error.status || error.data && error.data.status));
  return prepared && prepared.mutation && context.kind === 'autosave' && context.collection && httpStatus >= 400;
 }
 function quietAutosaveError(error) {
  // Core leaves this rejected autosave silent. Retain the server diagnostic,
  // without reporting persistence or advancing the saved representation.
  setStatus({error});
  return Object.assign({}, error, {code: 'rest_autosave_no_changes', originalError: error});
 }
 async function execute(options, next) {
  const context = route(options);
  if (!context || !['GET','POST','PUT','PATCH'].includes((options.method || 'GET').toUpperCase()) || context.kind === 'revision' && (options.method || 'GET').toUpperCase() !== 'GET') { return next(options); }
  if (context.batch) {
   const requests = options.data && options.data.requests;
   if (!Array.isArray(requests)) { const error = new Error('representation'); lock(error); throw error; }
   let batchMutation = false;
   try {
   // Core batch requests retain native route identity and permission checks.
   const prepared = requests.map(request => {
    const child = {path: request.path, method: request.method, data: request.body, headers: request.headers};
    const match = route(child); return match ? {match, value: prepare(child, match)} : null;
   });
   if (prepared.filter(item => item && item.value.mutation).length > 1) { throw new Error('representation'); }
   batchMutation = prepared.some(item => item && item.value.mutation);
   if (batchMutation) { setStatus({pending: true}); }
   const response = await next(Object.assign({}, options, {data: Object.assign({}, options.data, {requests: requests.map((request, index) => prepared[index] ? Object.assign({}, request, {path: prepared[index].value.request.path, body: prepared[index].value.request.data, headers: prepared[index].value.request.headers}) : request)})}));
   const body = response instanceof Response ? await response.clone().json() : clone(response);
   if (!body || !Array.isArray(body.responses) || body.responses.length !== requests.length) { throw new Error('representation'); }
   for (let index = 0; index < body.responses.length; index++) {
    const item = body.responses[index], child = prepared[index];
    if (child && refusedAutosave({status: item.status}, child.match, child.value)) { item.body = quietAutosaveError(item.body); }
    if (child && item.status < 400) { item.body = await mapResponse(item.body, Object.assign({}, child.match, child.value), next, child.value.request); }
   }
   return response instanceof Response ? new Response(JSON.stringify(body), {status: response.status, headers: response.headers}) : body;
   } catch (error) { lock(error); throw error; }
   finally { if (batchMutation) { setStatus({pending: false}); } }
  }
  let prepared;
  try {
   prepared = prepare(options, context);
   if (prepared.mutation && context.kind === 'product') { handledRecoveryNotice = null; }
   if (prepared.mutation) { setStatus({pending: true}); }
   const mappedContext = Object.assign({}, context, {mutation: prepared.mutation, blocks: prepared.blocks, sequence: prepared.sequence === undefined ? sequence : prepared.sequence});
   let response;
   try { response = await next(prepared.request); }
   catch (error) { if (!prepared.mutation || context.kind !== 'product') { throw error; } return await recover(error, prepared, mappedContext, next); }
   const mapped = await mapResponse(response, mappedContext, next, prepared.request); unlock(); return mapped;
  } catch (error) {
   const structural = ['description_missing','description','root','syntax','history','representation'].includes(error.message);
   if (!structural && refusedAutosave(error, context, prepared)) { throw quietAutosaveError(error); }
   if (context.kind === 'product' && ['empty_content','rest_empty_content'].includes(error?.code)) { unlock(); setStatus({error}); throw error; }
   if (structural || representationError) { lock(error); }
   else if (prepared && prepared.mutation) {
    unlock(); setStatus({error});
    const message = errorMessage(error);
    const httpStatus = Number(error.status || error.data?.status);
    const validation = httpStatus === 400 && ['ic_epc_inline_price', 'ic_epc_inline_provider', 'ic_epc_inline_image'].includes(error.code);
    const conflict = httpStatus === 409 && ['ic_epc_layout_conflict', 'ic_epc_layout_source_conflict', 'ic_epc_layout_locked', 'ic_epc_layout_ambiguous'].includes(error.code) && typeof error.message === 'string' && error.message.length > 0;
    if (context.kind === 'product' && (validation || conflict) && wp.data.select('core/editor').isSavingPost()) {
     handledRecoveryNotice = {message, conflict, nativeMessage: conflict ? error.message : message, previous: wp.data.select('core/notices').getNotices?.().find(item => item.id === 'editor-save')};
    }
    wp.data.dispatch('core/notices').createErrorNotice(message, {id: KEY, isDismissible: false});
   }
   // Native read errors belong to their requesting UI, not the paired saver.
   throw error;
  }
  finally { if (prepared && prepared.mutation) { setStatus({pending: false}); } }
 }
 async function refreshAfterNativeSave() {
  const saved = baseline;
  const ownsInlineField = key => saved.editor.enabled && pairOwned(key);
  const result = await wp.apiFetch({path: config.path + '?context=edit', headers: {'X-IC-EPC-Layout-Editor': String(config.id), 'X-WP-Nonce': config.nonce}, __icEpcCanonicalReadback: true});
  const editor = result && result.ic_epc_full_layout_editor, state = result && result.ic_epc_full_layout_state && result.ic_epc_full_layout_state.layered;
  if (!editor || !state || !result.content || typeof result.content.raw !== 'string') { const error = new Error('representation'); lock(error); throw error; }
  if (editor.product_id !== config.id || editor.entity_id !== config.id || result.content.raw !== saved.description || editor.enabled !== saved.editor.enabled || editor.saved_override !== saved.editor.saved_override || Number(editor.featured_media || 0) !== Number(saved.editor.featured_media || 0) || editor.excerpt !== saved.editor.excerpt || INLINE_META.some(key => ownsInlineField(key) && editor.inline_meta?.[key] !== saved.editor.inline_meta?.[key])) {
   const error = {code: 'ic_epc_layout_conflict', status: 409}; lock(error); throw error;
  }
  // Native metabox saving follows the atomic REST pair and advances modified time.
  // Refresh only its CAS token after verifying the same pair. Keep the loaded source
  // generation/tree until a native mapped save/read can rebase them together.
  // The classic metabox owns its fields when the saved product uses no block layout.
  // Adopt native values only after the canonical pair has been verified.
  const inlineMeta = Object.assign({}, baseline.editor.inline_meta || {});
  INLINE_META.forEach(key => { if (!ownsInlineField(key)) { inlineMeta[key] = editor.inline_meta?.[key] ?? ''; } });
  baseline = Object.assign({}, baseline, {editor: Object.assign({}, baseline.editor, {inline_meta: inlineMeta}), state: Object.assign({}, baseline.state, {state_token: state.state_token})});
  setStatus({previewGeneration: status.previewGeneration + 1});
 }

 const installMiddleware = wp.apiFetch.use.bind(wp.apiFetch);
 function middleware(options, next) {
  if (options.__icEpcTransportMapped || options.__icEpcCanonicalReadback) { return next(options); }
  const context = route(options), mutation = !['GET','HEAD','OPTIONS'].includes((options.method || 'GET').toUpperCase());
  if (!context) { return next(options); }
  const scoped = Object.assign({}, options, {__icEpcTransportMapped: true});
  if (!mutation) { return execute(scoped, next); }
  const result = queue.then(() => execute(scoped, next)); queue = result.catch(() => {}); return result;
 }
 installMiddleware(middleware);
 // Keep this representation boundary outside subsequently registered middleware.
 // Older copies become transparent for marked requests, so mapping runs once.
 wp.apiFetch.use = function (nextMiddleware) { installMiddleware(nextMiddleware); installMiddleware(middleware); };
 // This is validation only. The edited tree has a single owner: native core data.
 const EMPTY_AUTOSAVE = KEY + '-empty-auto-draft';
 let lastRaw, lastEnabled, autosaveLocked = false;
 function syncEditor() {
  const editor = wp.data.select('core/editor');
  if (!editor || editor.getCurrentPostId() !== config.id) { return; }
  deduplicateRecoveryNotice(editor);
  const raw = editor.getEditedPostContent(), enabled = effectiveEnabled();
  // Native saveability sees the combined layout. Autosave must instead inspect
  // the canonical fields that core will receive after the transport split.
  let empty = false;
  if (config.autoDraft && editor.getCurrentPostAttribute('status') === 'auto-draft') {
   const text = value => String(value && typeof value === 'object' ? value.raw || '' : value || '').trim();
   try { empty = !text(editor.getEditedPostAttribute('title')) && !text(getEditedDescription()) && !text(editor.getEditedPostAttribute('excerpt')); } catch (error) { /* Structural validation owns invalid trees. */ }
  }
  if (empty !== autosaveLocked) {
   autosaveLocked = empty;
   wp.data.dispatch('core/editor')[empty ? 'lockPostAutosaving' : 'unlockPostAutosaving'](EMPTY_AUTOSAVE);
  }
  if (raw === lastRaw && enabled === lastEnabled) { return; } lastRaw = raw; lastEnabled = enabled;
  try { if (/<!--\s*wp:ic-epc\/layout(?:\s|\/|-->)/.test(raw || '')) { validate(raw); } else if (enabled) { throw new Error('description_missing'); } if (!representationError) { unlock(); } }
  catch (error) { lock(error); }
 }
 wp.data.subscribe(syncEditor);
 syncEditor();
 window.icEpcFullLayout = {version: 1, inherited, merge, split, validate, serialize, compare, refreshAfterNativeSave, getEditedDescription, getRecoveryDescription, getBaseline: () => baseline, getStatus: () => status, subscribe: listener => { listeners.add(listener); return () => listeners.delete(listener); }, isVirtual: virtual, findDescription: findEditorDescription, errorMessage, enabledKey: ENABLED, overrideKey: OVERRIDE};
})(window.wp, window.icEpcFullLayoutConfig);
