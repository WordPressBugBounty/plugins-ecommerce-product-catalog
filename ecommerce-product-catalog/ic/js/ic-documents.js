/**
 * Opt-in protected document collections. No library dependencies.
 *
 * @package impleCode
 */

(function () {
	'use strict';
	var widgets = new WeakMap();
	function tr(root, value) {
		var strings = widgets.get( root ).config.strings || {}; return strings[value] || value; }
	function element(tag, className, text) {
		var node       = document.createElement( tag );
		node.className = className || '';
		if (text !== undefined) {
			node.textContent = text; }
		return node;
	}
	function button(className, text) {
		var node = element( 'button', className, text ); node.type = 'button'; return node;
	}
	function emit(root) {
		var widget = widgets.get( root );
		root.dispatchEvent(
			new CustomEvent(
				'ic-documents:change',
				{bubbles: true, detail: {count: widget.state.count, state: widget.state, failed: widget.queue.filter(
					function (item) {
						return item.failed; }
				).length}}
			)
		);
	}
	function request(root, method, body) {
		var widget = widgets.get( root );
		return fetch( widget.config.url, {method: method, credentials: 'same-origin', cache: 'no-store', headers: {'X-WP-Nonce': widget.config.nonce, 'Content-Type': 'application/json'}, body: body ? JSON.stringify( body ) : undefined} ).then(
			function (response) {
				return response.json().then(
					function (data) {
						if ( ! response.ok) {
								throw new Error( data.message || tr( root, 'Upload failed.' ) ); } return data; }
				);
			}
		);
	}
	function showError(root, text) {
		var node = root.querySelector( '.ic-documents-errors' ); node.replaceChildren();
		var messages = Array.isArray( text ) ? text : (text ? [text] : []);
		messages.forEach( function (message, index) {
			if (index) { node.append( document.createTextNode( '\n' ) ); }
			if (message && typeof message === 'object' && typeof message.label === 'string' && typeof message.reason === 'string') {
				node.append( element( 'strong', '', tr( root, "%s wasn't saved:" ).replace( '%s', message.label ) ), document.createTextNode( ' ' + message.reason ) );
			} else { node.append( document.createTextNode( String( message ) ) ); }
		} );
		node.classList.toggle( 'ic-documents-error', messages.length > 0 );
	}
	function previewFallback(root, figure, preview, caption, file, img) {
		if ( ! root.contains( figure ) || ! preview.contains( img )) {
			return; }
		figure.classList.add( 'ic-documents-chip' );
		root.classList.add( 'ic-documents-has-preview-error' );
		preview.replaceChildren( element( 'span', 'ic-documents-type', 'FILE' ) );
		caption.prepend( element( 'div', 'ic-documents-name', file.name ) );
	}
	function reconcileSingle(root) {
		var widget = widgets.get( root );
		if (widget.config.multiple) {
			return; }
		var pending = widget.queue.length > 0;
		var uploading = widget.queue.some( function (item) { return item.started && ! item.failed; } );
		root.classList.add( 'ic-documents-single-mode' );
		root.classList.toggle( 'ic-documents-single', widget.state.count > 0 || pending );
		root.classList.toggle( 'ic-documents-has-saved', widget.state.count > 0 );
		root.classList.toggle( 'ic-documents-single-uploading', uploading );
		root.querySelector( '.ic-documents-saved' ).hidden = uploading;
	}
	function render(root, state) {
		var widget = widgets.get( root );
		if (state.version && widget.state.version && state.version < widget.state.version) {
			return; }
		widget.state = state;
		root.classList.remove( 'ic-documents-has-preview-error' );
		var saved = root.querySelector( '.ic-documents-saved' ); saved.replaceChildren();
		reconcileSingle( root );
		state.files.forEach(
			function (file) {
				var figure  = element( 'figure', 'ic-documents-file' + (file.preview ? '' : ' ic-documents-chip') );
				var preview = element( 'a', 'ic-documents-preview' ); preview.href = file.url; preview.target = '_blank'; preview.rel = 'noopener';
				if (file.preview) {
					var img = element( 'img' ); img.alt = file.name; img.loading = 'lazy'; img.decoding = 'async'; preview.append( img ); } else {
								preview.append( element( 'span', 'ic-documents-type', file.type === 'application/pdf' ? 'PDF' : 'FILE' ) ); }
					figure.append( preview );
					var caption = element( 'figcaption' );
					if ( ! file.preview) {
						caption.append( element( 'div', 'ic-documents-name', file.name ) ); }
					var label       = file.status === 'review' ? tr( root, 'Under review' ) : tr( root, 'Saved' );
					var captionText = ! file.preview ? Math.max( 1, Math.round( file.size / 1024 ) ) + ' KB · ' + label + ' · ' + file.time : (file.status === 'review' ? tr( root, '%s · saved %s' ).replace( '%s', label ).replace( '%s', file.time ) : (state.fresh_id === file.id ? tr( root, 'Saved' ) + ' · ' + file.uploader : (file.own ? tr( root, 'You' ) : file.uploader)) + ' · ' + file.time);
					if (file.status === 'rejected' && file.reason) { captionText = rejectionMessage( root, file ); }
					caption.append( element( 'span', 'ic-documents-caption', captionText ) );
					figure.append( caption );
					if (file.remove) {
						var remove = button( 'ic-documents-remove', '' ); remove.setAttribute( 'aria-label', tr( root, 'Remove %s' ).replace( '%s', file.name ) ); var cross = element( 'span', '', '×' ); cross.setAttribute( 'aria-hidden', 'true' ); remove.append( cross );
						remove.onclick = function () {
							if (figure.querySelector( '.ic-documents-confirm' )) {
								return; }
							var confirm = element( 'div', 'ic-documents-confirm', tr( root, file.preview ? 'Remove this photo?' : 'Remove this file?' ) + ' ' );
							var yes     = button( 'ic-documents-link', tr( root, 'Remove' ) ); var keep = button( 'ic-documents-link', tr( root, 'Keep' ) ); confirm.append( yes, document.createTextNode( ' · ' ), keep ); caption.append( confirm );
							keep.onclick = function () {
								confirm.remove(); remove.focus(); };
							yes.onclick  = function () {
								yes.disabled = true; request( root, 'DELETE', {file_id: file.id} ).then(
									function (data) {
												render( root, data ); emit( root ); }
								).catch(
									function (error) {
											yes.disabled = false; showError(
												root,
												error.message
											); }
								); };
						}; figure.append( remove );
					}
					saved.append( figure );
					if (file.preview) {
						img.onerror = function () {
							previewFallback( root, figure, preview, caption, file, img ); };
						img.src     = file.preview;
						if (img.complete && ! img.naturalWidth) {
							previewFallback( root, figure, preview, caption, file, img ); }
					}
			}
		);
		var limit = widget.config.multiple && state.count >= widget.config.maxFiles;
		root.querySelectorAll( '.ic-documents-choose,.ic-documents-camera' ).forEach(
			function (node) {
				node.disabled = limit; }
		);
		root.querySelector( '.ic-documents-drop' ).classList.toggle( 'ic-documents-limit', limit );
		var status         = root.querySelector( '.ic-documents-status' );
		status.textContent = limit ? tr( root, "You've reached the limit of %d files. Remove one to add another." ).replace( '%d', widget.config.maxFiles ) : tr( root, state.count === 1 ? '%d file saved' : '%d files saved' ).replace( '%d', state.count );
		status.classList.toggle( 'ic-documents-info', limit );
		var summary = root.querySelector( '.ic-documents-single-summary' );
		if (summary) {
			summary.remove(); }
		if ( ! widget.config.multiple && state.count) {
			var file = state.files[0]; var summaryText = file.status === 'accepted' ? tr( root, 'Accepted' ) : (file.status === 'rejected' ? (file.reason ? rejectionMessage( root, file ) : tr( root, 'Rejected. Upload a new photo.' )) : tr( root, '%s · saved %s' ).replace( '%s', tr( root, 'Under review' ) ).replace( '%s', file.time )); summary = element( 'div', 'ic-documents-single-summary ic-documents-status-' + file.status, summaryText ); root.querySelector( '.ic-documents-drop' ).prepend( summary ); }
		var choose         = root.querySelector( '.ic-documents-choose' );
		choose.textContent = ! widget.config.multiple && state.count ? tr( root, 'Replace photo' ) : tr( root, widget.config.multiple ? 'Choose files' : 'Choose file' );
		var help           = root.querySelector( '.ic-documents-replace-help' );
		if ( ! widget.config.multiple && state.count && widget.config.moderated && ! help) {
			help = element( 'span', 'ic-documents-replace-help', ' ' + tr( root, 'A new photo replaces this one and goes back for review.' ) ); root.querySelector( '.ic-documents-help' ).append( help ); }
		if (help && ! state.count) {
			help.remove(); }
	}
	function rejectionMessage(root, file) {
		return tr( root, file.type && file.type.indexOf( 'image/' ) === 0 ? 'Rejected: %s. Upload a new photo.' : 'Rejected: %s.' ).replace( '%s', file.reason );
	}
	function failures(root) {
		var widget   = widgets.get( root ), count = widget.queue.filter(
			function (item) {
				return item.failed; }
		).length;
		var messages = widget.refusals.slice();
		if (count) {
			if ( ! widget.config.multiple) { messages.push( widget.state.count ? widget.config.singleFailureSaved : widget.config.singleFailure ); } else {
			messages.push( tr( root, count === 1 ? "%d file didn't upload. Check your connection and tap Retry. Saved files are kept." : "%d files didn't upload. Check your connection and tap Retry. Saved files are kept." ).replace( '%d', count ) ); } }
		showError( root, messages ); emit( root );
	}
	function runNext(root) {
		var widget = widgets.get( root );
		if (widget.active) {
			return; }
		var item = widget.queue.find(
			function (entry) {
				return ! entry.failed && ! entry.started; }
		);
		if ( ! item) {
			return; }
		widget.active = true; item.started = true;
		var form = new FormData(); form.append( 'file', item.file ); form.append( 'request_id', item.requestId );
		Object.keys( item.extra ).forEach(
			function (key) {
				form.append( key, item.extra[key] ); }
		);
		item.node.className = 'ic-documents-file ic-documents-uploading'; item.node.replaceChildren();
		var preview = element( 'div', 'ic-documents-progress' + (widget.config.multiple ? '' : ' ic-documents-preview') ); var progress = element( 'progress' ); progress.max = 100; progress.value = 0; progress.setAttribute( 'role', 'progressbar' ); progress.setAttribute( 'aria-label', item.file.name ); progress.setAttribute( 'aria-valuemin', '0' ); progress.setAttribute( 'aria-valuemax', '100' ); progress.setAttribute( 'aria-valuenow', '0' ); preview.append( progress );
		var caption = element( 'figcaption', '', tr( root, 'Uploading… %d%' ).replace( '%d', '0' ) ); item.node.append( preview, caption ); reconcileSingle( root ); failures( root );
		var xhr = new XMLHttpRequest(); xhr.open( 'POST', widget.config.url ); xhr.setRequestHeader( 'X-WP-Nonce', widget.config.nonce );
		xhr.upload.onprogress = function (event) {
			if (event.lengthComputable) {
				var percent = Math.round( event.loaded / event.total * 100 ); progress.value = percent; progress.setAttribute( 'aria-valuenow', String( percent ) ); caption.textContent = tr( root, 'Uploading… %d%' ).replace( '%d', percent ); } };
		function failed(message, refused) {
			widget.active = false;
			if (refused) {
				widget.queue.splice( widget.queue.indexOf( item ), 1 ); item.node.remove();
				widget.refusals.push( message || tr( root, 'Upload failed.' ) ); reconcileSingle( root ); failures( root ); runNext( root ); return;
			}
			item.failed = true; item.started = false; item.node.className = 'ic-documents-file ic-documents-failed'; item.node.replaceChildren();
			item.node.append( element( 'div', 'ic-documents-failed-image' + (widget.config.multiple ? '' : ' ic-documents-preview') ), element( 'span', '', tr( root, 'Upload failed.' ) + ' ' ) );
			var retry = button( 'ic-documents-link', tr( root, 'Retry' ) ); item.node.append( retry ); retry.onclick = function () {
				item.failed = false; runNext( root ); };
			reconcileSingle( root ); failures( root ); runNext( root );
		}
		xhr.onerror                  = function () {
			failed(); }; xhr.onabort = function () {
				failed(); };
		xhr.onload                   = function () {
			var data; try {
				data = JSON.parse( xhr.responseText ); } catch (error) {
				failed(); return; }
				if (xhr.status < 200 || xhr.status >= 300) {
					failed( data.data && data.data.refusal ? data.data.refusal : data.message, xhr.status >= 400 && xhr.status < 500 ); return; }
				widget.active = false; widget.queue.splice( widget.queue.indexOf( item ), 1 ); item.node.remove(); render( root, data ); failures( root ); runNext( root );
		}; xhr.send( form );
	}
	function addFiles(root, files) {
		var widget = init( root );
		var event  = new CustomEvent( 'ic-documents:before-upload', {bubbles: true, cancelable: true, detail: {parameters: {}}} );
		if ( ! root.dispatchEvent( event )) {
			return; }
		if ( ! widget.config.multiple && widget.queue.length) {
			return; }
		widget.refusals = [];
		(widget.config.multiple ? Array.from( files ) : Array.from( files ).slice( 0, 1 )).forEach(
			function (file) {
				var node = element( 'figure', 'ic-documents-file' ); root.querySelector( '.ic-documents-pending' ).append( node );
				widget.queue.push( {file: file, node: node, failed: false, started: false, extra: Object.assign( {}, event.detail.parameters ), requestId: 'document_' + Date.now().toString( 36 ) + '_' + Math.random().toString( 36 ).slice( 2 )} );
			}
		); runNext( root );
	}
	function init(root) {
		if (widgets.has( root )) {
			return widgets.get( root ); }
		var widget = {config: JSON.parse( root.dataset.config ), state: JSON.parse( root.dataset.state ), queue: [], refusals: [], active: false}; widgets.set( root, widget ); root.querySelector( '.ic-documents-input' ).required = false; root.classList.add( 'ic-documents-ready' ); render( root, widget.state ); emit( root ); return widget;
	}
	function scan() {
		document.querySelectorAll( '.ic-documents' ).forEach( init ); }
	/**
	 * Reload a widget's authorized collection without replacing its upload/Retry queue.
	 *
	 * @param {Element} root An .ic-documents widget element.
	 * @return {Promise<Object>} Current version-reconciled state after the change event.
	 */
	function refresh(root) {
		init( root );
		return request( root, 'GET' ).then(
			function (state) {
				render( root, state ); emit( root ); return widgets.get( root ).state;
			}
		);
	}
	if (window.implecode && window.implecode.ic && window.implecode.ic.addAction) {
		window.implecode.ic.addAction( 'ic_screen_updated', function (container) {
			var root = container && container[0] ? container[0].closest( '.ic-documents' ) : null;
			if (root) { refresh( root ).catch( function () {} ); }
		} );
	}
	window.icDocuments         = window.icDocuments || {};
	window.icDocuments.refresh = refresh;
	document.addEventListener(
		'click',
		function (event) {
			var toggle = event.target.closest( '.ic-document-reject-open,.ic-document-reject-cancel' );
			if (toggle) {
				event.preventDefault();
				var controls = toggle.closest( '.ic-document-reject' ), open = controls.querySelector( '.ic-document-reject-open' ), inline = controls.querySelector( '.ic-document-reject-inline' ), input = inline.querySelector( 'input[type=text]' ), cancel = toggle.classList.contains( 'ic-document-reject-cancel' );
				inline.hidden = cancel; open.hidden = ! cancel; open.setAttribute( 'aria-expanded', String( ! cancel ) );
				if (cancel) { input.value = ''; open.focus(); } else { input.focus(); }
				return;
			}
			var root = event.target.closest( '.ic-documents' ); if ( ! root) {
				return; } init( root );
			if (event.target.closest( '.ic-documents-camera' )) {
				root.querySelector( '.ic-documents-camera-input' ).click(); }
			if (event.target.closest( '.ic-documents-choose' )) {
				root.querySelector( '.ic-documents-input' ).click(); }
		}
	);
	document.addEventListener(
		'change',
		function (event) {
			if (event.target.matches( '.ic-documents-input,.ic-documents-camera-input' )) {
				addFiles( event.target.closest( '.ic-documents' ), event.target.files ); event.target.value = ''; } }
	);
	document.addEventListener(
		'dragover',
		function (event) {
			if (event.target.closest( '.ic-documents-drop' )) {
				event.preventDefault(); } }
	);
	document.addEventListener(
		'drop',
		function (event) {
			var drop = event.target.closest( '.ic-documents-drop' ); if (drop) {
				event.preventDefault(); addFiles(
					drop.closest( '.ic-documents' ),
					event.dataTransfer.files
				); } }
	);
	new MutationObserver( scan ).observe( document.documentElement, {childList: true, subtree: true} );
	if (document.readyState === 'loading') {
		document.addEventListener( 'DOMContentLoaded', scan ); } else {
		scan(); }
}());
