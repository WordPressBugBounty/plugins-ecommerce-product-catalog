(function ($) {
	'use strict';

	function targetKey(value) {
		return String(value || icAIAdmin.targetKey || '');
	}

	function escapeHtml(value) {
		return $('<div>').text(value == null ? '' : String(value)).html();
	}

	function buildSettingsUrl(planSlug, billingMode, usePublicBilling) {
		var url = new URL(icAIAdmin.settingsUrl, window.location.origin);

		if (planSlug) {
			url.searchParams.set('ic_ai_open_checkout', planSlug);
			url.searchParams.set('ic_ai_source', 'editor');
		}
		if (billingMode) {
			url.searchParams.set('ic_ai_open_billing', billingMode);
			url.searchParams.set('ic_ai_source', 'editor');
			if (usePublicBilling) {
				url.searchParams.set('ic_ai_billing_public', '1');
			}
		}

		return url.toString();
	}

	function safeNavigationUrl(value) {
		try {
			var url = new URL(String(value || ''), window.location.origin);

			return (url.protocol === 'http:' || url.protocol === 'https:') ? url.toString() : '';
		} catch (e) {
			return '';
		}
	}

	function loadingWords(includeIntro) {
		var words = Array.isArray(icAIAdmin.loadingWords) && icAIAdmin.loadingWords.length ? icAIAdmin.loadingWords.slice() : ['Drafting', 'Editing', 'Revising', 'Polishing', 'Structuring', 'Refining', 'Clarifying', 'Composing'];

		if (false !== includeIntro) {
			words.unshift(icAIAdmin.messages.loading);
		}

		return words;
	}

	function isValidLoadingPaletteColor(color) {
		return /^#(?:[0-9a-f]{3}|[0-9a-f]{6})$/i.test(String(color == null ? '' : color));
	}

	function loadingPalette() {
		var palette = Array.isArray(icAIAdmin.loadingPalette) ? icAIAdmin.loadingPalette.filter(isValidLoadingPaletteColor) : [];

		if (!palette.length) {
			palette = ['#1e1e1e', '#3858e9', '#7b90ff'];
		}

		return palette;
	}

	function loadingPaletteStops(palette) {
		var weights = [9, 17, 11, 19, 13, 16, 15];
		var stopCount = palette.length > 1 ? palette.length : 2;
		var totalWeight = 0;
		var stops = [{ position: 0, color: palette[0] }];
		var cursor = 0;
		var index;
		var segment;
		var holdStart;

		for (index = 0; index < stopCount; index += 1) {
			totalWeight += weights[index % weights.length];
		}

		for (index = 0; index < stopCount; index += 1) {
			segment = weights[index % weights.length] / totalWeight * 100;
			holdStart = Math.min(99.5, cursor + Math.max(segment * 0.45, 3.5));

			if (index > 0) {
				stops.push({
					position: Math.round(cursor * 1000) / 1000,
					color: palette[index % palette.length]
				});
			}

			stops.push({
				position: Math.round(holdStart * 1000) / 1000,
				color: palette[index % palette.length]
			});

			cursor += segment;
		}

		stops.push({ position: 100, color: palette[0] });

		return stops;
	}

	function ensureLoadingPaletteAnimation() {
		var palette = loadingPalette();
		var styleId = 'ic-ai-loading-palette-animation';
		var animationName = 'ic-ai-loading-palette-shift-' + palette.join('-').replace(/[^a-z0-9]+/ig, '-').replace(/^-+|-+$/g, '').toLowerCase();
		var stops = loadingPaletteStops(palette);
		var styleTag = document.getElementById(styleId);
		var keyframes = [];
		var index;

		for (index = 0; index < stops.length; index += 1) {
			keyframes.push(stops[index].position + '% { color: ' + stops[index].color + '; }');
		}

		if (!styleTag) {
			styleTag = document.createElement('style');
			styleTag.id = styleId;
			document.head.appendChild(styleTag);
		}

		if (styleTag.getAttribute('data-animation-name') !== animationName) {
			styleTag.textContent = '@keyframes ' + animationName + ' { ' + keyframes.join(' ') + ' }';
			styleTag.setAttribute('data-animation-name', animationName);
		}

		return animationName;
	}

	function loadingDotsMarkup() {
		return '<span class="ic-ai-loading-dots" aria-hidden="true">...</span>';
	}

	function normalizedLoadingWord(word) {
		return String(word == null ? '' : word).replace(/\.+\s*$/, '');
	}

	function loadingWordMarkup(word) {
		return '<span class="ic-ai-loading-word">' + escapeHtml(normalizedLoadingWord(word)) + '</span>' + loadingDotsMarkup();
	}

	function shuffleLoadingWords(words) {
		var shuffled = Array.isArray(words) ? words.slice() : [];
		var firstWord = shuffled.shift();
		var index;
		var swapIndex;
		var swapValue;

		for (index = shuffled.length - 1; index > 0; index -= 1) {
			swapIndex = Math.floor(Math.random() * (index + 1));
			swapValue = shuffled[index];
			shuffled[index] = shuffled[swapIndex];
			shuffled[swapIndex] = swapValue;
		}

		if (typeof firstWord !== 'undefined') {
			shuffled.unshift(firstWord);
		}

		return shuffled;
	}

	function formatElapsedTime(seconds) {
		var minutes = Math.floor(seconds / 60);
		var remainder = seconds % 60;

		return minutes + ':' + (remainder < 10 ? '0' : '') + remainder;
	}

	function randomWordDelay() {
		return (3 + Math.floor(Math.random() * 5)) * 1000;
	}

	function scheduleNextWordRotation(state) {
		state.wordTimeoutId = window.setTimeout(state.rotateWord, randomWordDelay());
	}

	function clearLoadingState($results) {
		var state = $results.data('icAiLoadingState');

		if (!state) {
			return;
		}

		if (state.intervalId) {
			window.clearInterval(state.intervalId);
		}
		if (state.wordTimeoutId) {
			window.clearTimeout(state.wordTimeoutId);
		}

		$results.removeData('icAiLoadingState');
	}

	function startLoadingState($results, options) {
		var config = $.extend({
			compact: false
		}, options || {});
		var words = shuffleLoadingWords(loadingWords(!config.compact));
		var stateClassName = config.compact ? ' ic-ai-loading-state-compact' : '';
		var state = {
			seconds: 0,
			wordIndex: 0,
			words: words,
			intervalId: 0,
			wordTimeoutId: 0,
			rotateWord: null
		};

		clearLoadingState($results);
		$results.html([
			'<div class="ic-ai-loading-state' + stateClassName + '">',
			'<p class="ic-ai-loading-wording" aria-hidden="true">', loadingWordMarkup(words[0]), '</p>',
			'<p class="ic-ai-loading-elapsed" aria-hidden="true"><span class="ic-ai-loading-elapsed-value">0:00</span></p>',
			'</div>'
		].join(''));

		state.$wording = $results.find('.ic-ai-loading-wording').first();
		state.$wording.css('animation-name', ensureLoadingPaletteAnimation());
		state.$elapsed = $results.find('.ic-ai-loading-elapsed-value').first();
		state.intervalId = window.setInterval(function () {
			state.seconds += 1;
			state.$elapsed.text(formatElapsedTime(state.seconds));
		}, 1000);
		state.rotateWord = function () {
			state.wordIndex = (state.wordIndex + 1) % state.words.length;
			state.$wording.html(loadingWordMarkup(state.words[state.wordIndex]));
			scheduleNextWordRotation(state);
		};
		scheduleNextWordRotation(state);

		$results.data('icAiLoadingState', state);
	}

	function updateEditorField(selector, value) {
		var $field = $(selector).first();
		var editor;

		if (!$field.length) {
			return;
		}

		$field.val(value).trigger('change');

		if ('content' === $field.attr('id') || 'excerpt' === $field.attr('id')) {
			if (window.tinymce) {
				editor = tinymce.get($field.attr('id'));
				if (editor) {
					editor.setContent(value);
					if ('classic' === icAIAdmin.editorType && typeof editor.setDirty === 'function') {
						editor.setDirty(true);
					}
				}
			}
		}
	}

	/**
	 * Synchronize a WordPress post field with Gutenberg's unsaved editor state.
	 *
	 * The classic editor update remains the fallback when Gutenberg is unavailable
	 * or its editor store rejects the update.
	 *
	 * @param {Object} config Field configuration.
	 * @param {*}      value  Value to apply.
	 * @return {boolean} Whether Gutenberg handled the value.
	 */
	function applyGutenbergPostFieldAdapter(config, value) {
		var fieldMap = {
			post_title: 'title',
			post_excerpt: 'excerpt',
			post_content: 'content'
		};
		var editorField = fieldMap[config.post_field];
		var data = window.wp && window.wp.data;
		var dispatch;
		var update;

		if (!editorField || !data || typeof data.dispatch !== 'function') {
			return false;
		}

		try {
			dispatch = data.dispatch('core/editor');
			if (!dispatch || typeof dispatch.editPost !== 'function') {
				return false;
			}
			update = {};
			update[editorField] = value;
			if ('post_content' === config.post_field) {
				update.blocks = [];
				if (window.wp.blocks && typeof window.wp.blocks.parse === 'function') {
					try {
						update.blocks = window.wp.blocks.parse(String(value));
					} catch (error) {
						update.blocks = [];
					}
				}
			}
			dispatch.editPost(update);
		} catch (error) {
			return false;
		}

		return true;
	}

	var coreBlockRegistrationAttempted = false;

	/**
	 * Ensure the native raw handler has the core block definitions it needs.
	 *
	 * @param {Object} blocks WordPress blocks package.
	 * @return {boolean} Whether the required core block types are registered.
	 */
	function coreBlockRegistryReady(blocks) {
		var requiredTypes = ['core/paragraph', 'core/list', 'core/list-item'];
		var registeredTypes;
		var hasCoreType;

		if (!blocks || typeof blocks.rawHandler !== 'function' || typeof blocks.serialize !== 'function' ||
			typeof blocks.getBlockTypes !== 'function' || typeof blocks.getBlockType !== 'function' ||
			!window.wp.blockLibrary || typeof window.wp.blockLibrary.registerCoreBlocks !== 'function') {
			return false;
		}

		try {
			registeredTypes = blocks.getBlockTypes();
			if (!Array.isArray(registeredTypes)) {
				return false;
			}
			if (requiredTypes.every(function (blockName) { return !!blocks.getBlockType(blockName); })) {
				return true;
			}

			hasCoreType = registeredTypes.some(function (blockType) {
				return blockType && typeof blockType.name === 'string' && blockType.name.indexOf('core/') === 0;
			});
			if (hasCoreType || coreBlockRegistrationAttempted) {
				return false;
			}

			coreBlockRegistrationAttempted = true;
			window.wp.blockLibrary.registerCoreBlocks();

			return requiredTypes.every(function (blockName) { return !!blocks.getBlockType(blockName); });
		} catch (error) {
			return false;
		}
	}

	/**
	 * Convert raw post content through WordPress's native HTML-to-block pipeline.
	 *
	 * @param {Object} config Field configuration.
	 * @param {*}      value  Candidate field value.
	 * @return {*} Serialized block content, or the unchanged value on fallback.
	 */
	function normalizePostContentBlocks(config, value) {
		var blocks = window.wp && window.wp.blocks;
		var html;
		var parsed;
		var serialized;

		if (!config || 'post_field' !== config.type || 'post_content' !== config.post_field) {
			return value;
		}
		if ('classic' === icAIAdmin.editorType) {
			return value;
		}

		html = String(value);
		if (/<!--\s*\/?wp:/i.test(html) || !coreBlockRegistryReady(blocks)) {
			return value;
		}

		try {
			parsed = blocks.rawHandler({ HTML: html });
			if (!Array.isArray(parsed) || !parsed.length) {
				return value;
			}
			serialized = blocks.serialize(parsed);
			return serialized ? serialized : value;
		} catch (error) {
			return value;
		}
	}

	function replaceEditorPayload(payload, value) {
		if ('__value__' === payload) {
			return value;
		}
		if (Array.isArray(payload)) {
			return payload.map(function (item) {
				return replaceEditorPayload(item, value);
			});
		}
		if (payload && typeof payload === 'object') {
			var mapped = {};
			$.each(payload, function (key, item) {
				mapped[key] = replaceEditorPayload(item, value);
			});
			return mapped;
		}
		return payload;
	}

	/**
	 * Runs an extension-provided editor adapter.
	 *
	 * @param {Object} config Field configuration.
	 * @param {*}      value  Value to apply.
	 * @return {boolean} Whether the adapter handled the value.
	 */
	function applyEditorAdapter(config, value) {
		var editor = config.editor || {};
		var adapters = window.icAIEditorAdapters || {};
		var adapter = adapters[editor.adapter];

		return typeof adapter === 'function' ? !!adapter(config, value) : false;
	}

	function updateRepeatedEditorFields(config, values) {
		var normalizedValues = Array.isArray(values) ? values : [values];
		var $inputs = $(config.input_selector);
		var $row = $inputs.first().closest('tr');
		var $addButton = config.repeater_add_selector && $row.length ? $row.find(config.repeater_add_selector).first() : $();

		while ($addButton.length && $inputs.length < normalizedValues.length) {
			$addButton.trigger('click');
			$inputs = $(config.input_selector);
		}

		$inputs.each(function (index) {
			var nextValue = Object.prototype.hasOwnProperty.call(normalizedValues, index) ? normalizedValues[index] : '';

			$(this).val(nextValue).trigger('change');
		});
	}

	function applyEditorValue(config, value) {
		if (Array.isArray(value)) {
			updateRepeatedEditorFields(config, value);
			return;
		}

		if (config.input_selector) {
			updateEditorField(config.input_selector, value);
		}
	}

	function renderFieldPreview(fieldKey, config, value) {
		var preview = typeof value === 'object' ? JSON.stringify(value, null, 2) : String(value);

		return [
			'<div class="ic-ai-preview-field" data-field-key="', escapeHtml(fieldKey), '">',
			'<label><input type="checkbox" class="ic-ai-apply-toggle" checked="checked" /> ',
			escapeHtml(config.label || fieldKey),
			'</label>',
			'<textarea class="widefat ic-ai-preview-value" rows="4" readonly="readonly">', escapeHtml(preview), '</textarea>',
			'</div>'
		].join('');
	}

	function sourceEvidenceHtml(evidence) {
		var parts = [];

		if (!evidence || typeof evidence !== 'object') {
			return '';
		}
		if (evidence.label) {
			parts.push(escapeHtml(evidence.label));
		}
		if (evidence.quote) {
			parts.push('<q>' + escapeHtml(evidence.quote) + '</q>');
		}

		return parts.length ? '<span class="ic-ai-source-evidence">' + parts.join(' ') + '</span>' : '';
	}

	// One PDF fill row: today's preview row showing the value with its store unit, the PDF tag and the evidence line.
	function renderSourceFillPreview(fill, config) {
		return [
			'<div class="ic-ai-preview-field ic-ai-source-row" data-field-key="', escapeHtml(fill.key), '">',
			'<label><input type="checkbox" class="ic-ai-apply-toggle" checked="checked" /> ',
			escapeHtml(config.label || fill.key),
			' <span class="ic-ai-source-tag-sm">', escapeHtml(fill.tag || ''), '</span>',
			'</label>',
			'<textarea class="widefat ic-ai-preview-value" rows="4" readonly="readonly">', escapeHtml(String(fill.display != null ? fill.display : fill.value)), '</textarea>',
			sourceEvidenceHtml(fill.evidence),
			'</div>'
		].join('');
	}

	// One choose-one row: a radio per value read from the PDF, "Leave empty" preselected.
	function renderSourceChoice(choice, name) {
		var html = '<div class="ic-ai-preview-field ic-ai-source-choice" data-field-key="' + sourceAttr(choice.key) + '" data-ic-ai-choice="' + sourceAttr(choice.key) + '">';

		html += '<p class="ic-ai-source-choice-label">' + escapeHtml(choice.label || choice.key) + ' <span class="ic-ai-source-tag-sm">' + escapeHtml(choice.tag || '') + '</span></p>';
		html += '<p class="ic-ai-source-evidence">' + escapeHtml(choice.line || '') + '</p>';
		$.each(choice.options, function (index, option) {
			html += '<label class="ic-ai-source-option"><input type="radio" name="' + sourceAttr(name) + '" value="' + index + '" /> <span><strong>' + escapeHtml(String(option.display != null ? option.display : option.value)) + '</strong> ' + sourceEvidenceHtml(option.evidence) + '</span></label>';
		});
		html += '<label class="ic-ai-source-option"><input type="radio" name="' + sourceAttr(name) + '" value="" checked="checked" /> <span>' + escapeHtml(choice.leave || '') + '</span></label>';

		return html + '</div>';
	}

	function normalizedPreviewPayload(payload) {
		var normalized = {
			fields: {},
			meta: {}
		};

		if (!payload || typeof payload !== 'object') {
			return normalized;
		}
		if (payload.fields && typeof payload.fields === 'object') {
			normalized.fields = payload.fields;
		}
		if (payload.meta && typeof payload.meta === 'object') {
			normalized.meta = payload.meta;
		}

		return normalized;
	}

	// An AI suggestion with no visible content is never shown as applicable nor applied.
	function isEmptySuggestion(value) {
		var key;

		if (value === null || value === undefined || value === false) {
			return true;
		}
		if (Array.isArray(value)) {
			for (key = 0; key < value.length; key++) {
				if (!isEmptySuggestion(value[key])) {
					return false;
				}
			}
			return true;
		}
		if (typeof value === 'object') {
			for (key in value) {
				if (Object.prototype.hasOwnProperty.call(value, key) && !isEmptySuggestion(value[key])) {
					return false;
				}
			}
			return true;
		}
		if (typeof value !== 'string') {
			return false;
		}

		return value.replace(/<!--[\s\S]*?-->/g, '').replace(/<[^>]*>/g, '').replace(/&nbsp;|&#160;|&#xa0;/gi, ' ').replace(/[\s\u00a0\u200b]+/g, '') === '';
	}

	function renderPreviewResults($results, payload) {
		var previewPayload = normalizedPreviewPayload(payload);
		var fields = previewPayload.fields;
		var questions = normalizedQuestions(payload);
		var fieldHtml = '';
		var html = questions.length ? '<div class="ic-ai-question-box" aria-live="polite" aria-label="' + escapeHtml(icAIAdmin.messages.questionsButton) + '"></div>' : '';
		var $docsBox = $results.closest('.ic-ai-metabox');
		var docs = sourceBox($docsBox);
		var fillConfigs = {};
		var choices = {};

		if (docs && payload && payload.source && payload.source.state && payload.source !== $docsBox.data('icAiSourceView')) {
			renderSourceView($docsBox, payload.source);
		}
		if (docs && payload && payload.source && Array.isArray(payload.source.fills) && payload.source.fills.length) {
			fields = $.extend({}, fields);
			$.each(payload.source.fills, function (_, fill) {
				if (!fill || !fill.key || !fill.config || Object.prototype.hasOwnProperty.call(fields, fill.key) || icAIAdmin.fields[fill.key]) {
					return;
				}
				fillConfigs[fill.key] = $.extend({}, fill.config, { label: fill.label || fill.config.label });
				fields[fill.key] = String(fill.value);
				fieldHtml += fill.tag ? renderSourceFillPreview(fill, fillConfigs[fill.key]) : renderFieldPreview(fill.key, fillConfigs[fill.key], fields[fill.key]);
			});
		}
		if (docs && payload && payload.source && Array.isArray(payload.source.choices) && payload.source.choices.length) {
			$.each(payload.source.choices, function (_, choice) {
				if (!choice || !choice.key || !choice.config || !Array.isArray(choice.options) || !choice.options.length || Object.prototype.hasOwnProperty.call(fields, choice.key) || Object.prototype.hasOwnProperty.call(choices, choice.key) || icAIAdmin.fields[choice.key]) {
					return;
				}
				choices[choice.key] = {
					config: $.extend({}, choice.config, { label: choice.label || choice.config.label }),
					options: choice.options
				};
				fieldHtml += renderSourceChoice(choice, 'ic-ai-source-choice-' + choice.key);
			});
		}

		$.each(fields, function (fieldKey, value) {
			if (!icAIAdmin.fields[fieldKey] || isEmptySuggestion(value)) {
				return;
			}

			fieldHtml += renderFieldPreview(fieldKey, icAIAdmin.fields[fieldKey], value);
		});
		$results.data('aiSourceFills', fillConfigs).data('aiSourceChoices', choices);
		if (docs) {
			$results.data('icAiPayload', payload || null);
		}
		if (docs && fieldHtml) {
			fieldHtml = '<p class="ic-ai-source-section">' + escapeHtml(sourceText('suggestions')) + '</p>' + fieldHtml;
		}

		if (!fieldHtml && !questions.length) {
			html = '<p class="description">' + escapeHtml(icAIAdmin.messages.noSuggestions) + '</p>';
		} else {
			html += fieldHtml;
			if (fieldHtml) {
				html += '<p><button type="button" class="button button-secondary ic-ai-apply-selected">' + escapeHtml(icAIAdmin.messages.apply) + '</button></p>';
			}
		}

		$results.data('aiFields', fields).data('aiMeta', previewPayload.meta).data('aiQuestions', questions).html(html);
		if (docs) {
			applySourceHierarchy($docsBox);
		}

		if (questions.length) {
			var $questionBox = $results.children('.ic-ai-question-box').first();
			var $reviewCard = $results.closest('.ic-ai-review-card');
			var answers = payload && payload.qa_answers && typeof payload.qa_answers === 'object' ? payload.qa_answers : {};

			renderQuestionBox($questionBox, questions, {
				answers: answers,
				formData: $('#post').length ? $('#post').serialize() : ($('#edittag').length ? $('#edittag').serialize() : ''),
				postId: $reviewCard.length ? Number($reviewCard.data('post-id') || 0) : icAIAdmin.postId,
				context: $reviewCard.length ? 'review' : '',
				$results: $results
			});
		}
	}

	function normalizedQuestions(payload) {
		if (!payload || typeof payload !== 'object' || !payload.questions || !payload.questions.length) {
			return [];
		}

		var questions = [];
		$.each(payload.questions, function (index, entry) {
			if (!entry || typeof entry !== 'object' || !entry.question) {
				return;
			}
			questions.push({
				id: entry.id ? String(entry.id) : 'q' + (questions.length + 1),
				question: String(entry.question),
				suggestions: entry.suggestions && entry.suggestions.length ? entry.suggestions.slice(0, 2) : []
			});
		});

		return questions;
	}

	function renderQuestionBox($container, questions, opts) {
		if (!$container || !$container.length || !questions || !questions.length) {
			return;
		}

		var options = opts || {};
		var state = {
			questions: questions,
			answers: options.answers && typeof options.answers === 'object' ? options.answers : {},
			index: 0,
			formData: options.formData || '',
			context: options.context || '',
			postId: options.postId || icAIAdmin.postId || 0,
			$results: options.$results && options.$results.length ? options.$results : null
		};

		$container.data('icAiQuestionState', state);
		renderCurrentQuestion($container);
	}

	function reviewQuestionsSaveLocally(state) {
		var review = reviewScreen();
		return !!state && 'review' === (state.context || '') && !!review && !review.singleMode;
	}

	function renderCurrentQuestion($container) {
		var state = $container.data('icAiQuestionState');
		if (!state) {
			return;
		}

		var question = state.questions[state.index];
		if (!question) {
			return;
		}

		var progress = icAIAdmin.messages.questionProgress
			.replace('%1$d', state.index + 1)
			.replace('%2$d', state.questions.length);
		var savedAnswer = state.answers[question.id] ? String(state.answers[question.id]) : '';
		var html = '<div class="ic-ai-question">';
		html += '<p class="ic-ai-question-progress description">' + escapeHtml(progress) + '</p>';
		html += '<p class="ic-ai-question-text"><strong>' + escapeHtml(question.question) + '</strong></p>';

		if (question.suggestions && question.suggestions.length) {
			html += '<p class="ic-ai-question-suggestions">';
			$.each(question.suggestions, function (index, suggestion) {
				html += '<button type="button" class="button ic-ai-question-suggestion">' + escapeHtml(String(suggestion)) + '</button> ';
			});
			html += '</p>';
		}

		html += '<p><label class="ic-ai-question-custom-label">' + escapeHtml(icAIAdmin.messages.questionCustomLabel);
		html += '<textarea class="ic-ai-question-custom" rows="2">' + escapeHtml(savedAnswer) + '</textarea></label></p>';
		var isFinal = state.index >= state.questions.length - 1;
		var submitLabel = icAIAdmin.messages.questionSave;

		html += '<p class="ic-ai-question-actions">';
		html += '<button type="button" class="' + questionButtonClass($container) + ' ic-ai-question-next">' + escapeHtml( submitLabel ) + '</button> ';
		html += '<button type="button" class="button ic-ai-question-skip">' + escapeHtml(icAIAdmin.messages.questionSkip) + '</button>';
		html += '</p></div>';

		$container.html(html);
	}

	// One blue button per box in docs mode: next to a PDF card (sidebar) or the datasheet panel (review page) the question buttons are white.
	function questionButtonClass($container) {
		var $card = $container.closest('.ic-ai-review-card');
		var $box = $container.closest('.ic-ai-metabox');
		var view = $box.data('icAiSourceView');
		var white = $card.length ? $card.find('.ic-ai-source-review').length > 0 : (sourceBox($box) && !!view && !!view.card);

		return white ? 'button button-secondary' : 'button button-primary';
	}

	function advanceQuestion($container, answerText) {
		var state = $container.data('icAiQuestionState');
		if (!state) {
			return;
		}

		var question = state.questions[state.index];
		if (question) {
			if (answerText) {
				state.answers[question.id] = answerText;
			} else {
				// Skipping or clearing a question must retract any previously stored
				// answer (reopened-after-fail or qa_answers-prefilled review flows),
				// otherwise submitQuestionAnswers() would resend the stale value.
				delete state.answers[question.id];
			}
		}
		state.index += 1;

		if (state.index >= state.questions.length) {
			finishQuestionFlow( $container, state );
			return;
		}

		renderCurrentQuestion($container);
	}

	// Builds the non-interactive AI Credit usage indicator from a complete,
	// server-localized label; plural forms are never assembled here.
	function creditUsageContentHtml(text) {
		return (icAIAdmin.creditIcon ? String(icAIAdmin.creditIcon) : '') + escapeHtml(String(text));
	}

	function creditUsageHtml(text) {
		if (!text) {
			return '';
		}

		return '<span class="ic-ai-credit-usage">' + creditUsageContentHtml(text) + '</span>';
	}

	function renderQuestionConfirmation($container, state) {
		var answers = Object.keys(state.answers || {}).length;
		var refineLabel = icAIAdmin.messages.questionSubmit;
		var disabled = answers ? '' : ' disabled="disabled"';
		var usage = creditUsageHtml(icAIAdmin.messages.questionSubmitUsage);
		$container.html('<div class="ic-ai-question-confirmation"><p class="description">' + escapeHtml(answers ? icAIAdmin.messages.answersReady : icAIAdmin.messages.error) + '</p><p class="ic-ai-question-actions"><button type="button" class="' + questionButtonClass($container) + ' ic-ai-question-refine-confirm"' + disabled + '>' + escapeHtml(refineLabel) + '</button> ' + (usage ? usage + ' ' : '') + '<button type="button" class="button ic-ai-question-reopen">' + escapeHtml(icAIAdmin.messages.questionsReopen) + '</button></p></div>');
	}

	function finishQuestionFlow($container, state) {
		if ( reviewQuestionsSaveLocally( state ) ) {
			submitQuestionAnswers($container);
			return;
		}
		renderQuestionConfirmation($container, state);
	}

	// Renders an in-box reopen affordance so skip-all or a submit failure never
	// leaves the automatically opened questionnaire at a dead end.
	function renderQuestionsReopen($container, state) {
		if (!state) {
			return;
		}

		$container.html('<p class="ic-ai-question-actions"><button type="button" class="button ic-ai-question-reopen">' + escapeHtml(icAIAdmin.messages.questionsReopen) + '</button></p>');
	}

	function setQuestionRefineBusy($container, state, busy) {
		var $scope;

		if (busy) {
			if (state.refineButtons) {
				return;
			}

			$scope = $container.closest('.ic-ai-metabox, .ic-ai-review-card').first();
			if (!$scope.length) {
				$scope = $container;
			}

			state.refineButtons = [];
			$scope.find(':button').each(function () {
				state.refineButtons.push({
					element: this,
					disabled: !!this.disabled
				});
				$(this).prop('disabled', true);
			});
			return;
		}

		if (!state.refineButtons) {
			return;
		}

		$.each(state.refineButtons, function (_, buttonState) {
			$(buttonState.element).prop('disabled', buttonState.disabled);
		});
		delete state.refineButtons;
	}

	function submitQuestionAnswers($container, jobId) {
		var state = $container.data('icAiQuestionState');
		if (!state) {
			return;
		}

		var answers = [];
		$.each(state.questions, function (index, question) {
			if (state.answers[question.id]) {
				answers.push({
					id: question.id,
					question: question.question,
					answer: String(state.answers[question.id])
				});
			}
		});

		if (!answers.length) {
			renderQuestionsReopen($container, state);
			return;
		}

		setQuestionRefineBusy($container, state, true);
		startLoadingState($container);
		$container.append('<p class="screen-reader-text ic-ai-question-loading-status">' + escapeHtml(icAIAdmin.messages.loading) + '</p>');

		// Edit screens: re-serialize #post FRESH at submit time (also on each queued
		// retry, which re-enters this function) so title/content/custom-field edits made
		// while the question box was open are refined against, instead of the stale
		// snapshot captured when the box first opened. Review context keeps its own
		// review_fields snapshot mechanism below (do not re-serialize #post there).
		var formData = state.formData;
		var $sourceMetabox = state.$results ? state.$results.closest('.ic-ai-metabox') : $();
		if ('review' !== (state.context || '') && ( $('#post').length || $('#edittag').length || ( sourceBox($sourceMetabox) && $('form[class*="metabox-location-"]').length ) )) {
			if (window.tinymce) {
				tinymce.triggerSave();
			}
			formData = editorFormData($sourceMetabox);
		}

		var saveOnly = reviewQuestionsSaveLocally( state );
		var postData = {
			action: saveOnly ? 'ic_ai_save_review_answers' : 'ic_ai_submit_answers',
			nonce: icAIAdmin.nonce,
			target_key: targetKey(),
			object_id: state.postId,
			form_data: formData,
			context: state.context || '',
			job_id: jobId || '',
			answers: answers
		};
		if ('review' !== (state.context || '') && ('classic' === icAIAdmin.editorType || 'block' === icAIAdmin.editorType)) {
			postData.editor_type = icAIAdmin.editorType;
		}
		if ('review' === (state.context || '')) {
			postData.review_context = 1;
		}

		// On review screens submit the CURRENT review draft field values (saved draft
		// plus any unsaved edits) as the payload base so the refine does not drop the
		// reviewer's in-progress changes. Cached on the state so queued-retry/reopen
		// re-submits carry the same snapshot taken when the flow was completed.
		if ('review' === (state.context || '')) {
			if ( saveOnly || ! state.reviewFields ) {
				state.reviewFields = collectReviewDraftFields($container);
			}
			if (state.reviewFields) {
				postData.review_fields = state.reviewFields;
			}
		}

		$.post(icAIAdmin.ajaxUrl, postData).done(function (response) {
			clearLoadingState($container);

			if (!response || !response.success || !response.data) {
				renderAnswerSubmitError($container, state, null);
				return;
			}
			if (saveOnly) {
				$container.html( '<p class="description">' + escapeHtml( icAIAdmin.messages.answersSaved ) + '</p>' );
				setQuestionRefineBusy( $container, state, false );
				window.location = response.data.next_url;
				return;
			}

			var $results = state.$results;
			if (response.data.source) {
				renderSourceResponseView($container.closest('.ic-ai-metabox'), response.data);
			}
			if (!$results || !$results.length) {
				$results = $container.closest('.ic-ai-review-card, .ic-ai-metabox').find('.ic-ai-preview-results').first();
			}
			if ($results && $results.length) {
				renderPreviewResults($results, response.data);
				$results.prepend('<div class="notice notice-success inline ic-ai-question-feedback"><p>' + escapeHtml(icAIAdmin.messages.questionsDone) + '</p></div>');
				setQuestionRefineBusy($container, state, false);
				return;
			}

			// Review screen renders its refined draft server-side; reload to repaint it.
			$container.html('<p class="description">' + escapeHtml(icAIAdmin.messages.questionsDone) + '</p>');
			setQuestionRefineBusy($container, state, false);
			window.location.reload();
		}).fail(function (xhr) {
			var data = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;
			renderSourceResponseView($container.closest('.ic-ai-metabox'), data);
			renderAnswerSubmitError($container, state, data);
		}).always(function () {
			clearLoadingState($container);
		});
	}

	// Renders the same structured recovery UI the preview/regenerate flows use for
	// 409/429 payloads (queueable retry, upgrade/buy, license flow, plans) instead
	// of a dead-end generic error, and keeps the clarifying-questions CTA reopenable.
	function renderAnswerSubmitError($container, state, data) {
		var message = icAIAdmin.messages.error;

		clearLoadingState($container);
		if (data && data.code === 'ic_ai_review_locked' && data.list_url) {
			window.location = data.list_url;
			return;
		}

		// Accepted-but-pending refine: drive it through the same queued poll/retry helper the
		// single-preview and review-regenerate flows use, re-posting the answers with the job_id.
		if (data && data.queueable && data.job_id) {
			renderSinglePreviewQueuedRetry($container, $container, data, function (nextJobId) {
				submitQuestionAnswers($container, nextJobId);
			});
			return;
		}

		if (data && data.queueable) {
			$container.html(renderQueueableFeedback(normalizeSingleItemQueueablePayload(data, message), message));
		} else if (data && (data.license_flow || data.upgrade_url || data.buy_enhancements_url || data.plans)) {
			$container.html(renderRecoveryActions(data));
		} else {
			if (data && data.message) {
				message = data.message;
			}
			$container.html('<p class="notice notice-error inline">' + escapeHtml(message) + '</p>');
		}

		setQuestionRefineBusy($container, state, false);
		$container.append('<p class="ic-ai-question-actions"><button type="button" class="button ic-ai-question-reopen">' + escapeHtml(icAIAdmin.messages.questionsReopen) + '</button></p>');
	}

	function clearQueuedRetry($box, enableButton) {
		var state = $box.data('icAiQueuedRetry');
		var shouldEnable = enableButton !== false;

		if (state) {
			if (state.timeoutId) {
				window.clearTimeout(state.timeoutId);
			}
			if (state.intervalId) {
				window.clearInterval(state.intervalId);
			}

			$box.removeData('icAiQueuedRetry');
		}

		if (shouldEnable) {
			$box.find('.ic-ai-preview-button').prop('disabled', false);
		}
	}

	function clearSinglePreviewRetry($container) {
		var state = $container.data('icAiSinglePreviewRetry');

		if (state) {
			if (state.timeoutId) {
				window.clearTimeout(state.timeoutId);
			}
			if (state.intervalId) {
				window.clearInterval(state.intervalId);
			}

			$container.removeData('icAiSinglePreviewRetry');
		}
	}

	function queueReasonMessage(payload) {
		if (!payload || typeof payload !== 'object') {
			return '';
		}
		if (payload.limit_kind === 'window_rate') {
			return icAIAdmin.messages.queueWindow;
		}
		if (payload.limit_scope === 'global') {
			return icAIAdmin.messages.queueGlobal;
		}

		return icAIAdmin.messages.queueClient;
	}

	function queueableUpgradeAction(payload) {
		if (!payload || typeof payload !== 'object' || payload.limit_kind !== 'window_rate' || !payload.upgrade_url) {
			return null;
		}

		return {
			url: String(payload.upgrade_url),
			label: payload.upgrade_label ? String(payload.upgrade_label) : icAIAdmin.messages.upgradePlan
		};
	}

	function renderQueuedRetry($box, $results, payload, formData) {
		var delayMs = Math.max(1000, Number(payload && payload.retry_after_ms ? payload.retry_after_ms : 0) || (Math.max(1, Number(payload && payload.retry_after ? payload.retry_after : 1)) * 1000));
		var state = {
			remainingMs: delayMs,
			formData: formData,
			jobId: payload && payload.job_id ? String(payload.job_id) : '',
			timeoutId: 0,
			intervalId: 0
		};
		var upgradeAction = queueableUpgradeAction(payload);
		var retryMessage = queueReasonMessage(payload);

		clearQueuedRetry($box, false);

		function render() {
			var seconds = Math.max(1, Math.ceil(state.remainingMs / 1000));
			var html = '<div class="notice notice-warning inline ic-ai-preview-queued">';

			html += '<p><strong>' + escapeHtml(icAIAdmin.messages.queueTitle) + '</strong></p>';
			html += '<p>' + escapeHtml(payload && payload.message ? payload.message : icAIAdmin.messages.error) + '</p>';
			if (retryMessage) {
				html += '<p class="description">' + escapeHtml(retryMessage) + '</p>';
			}
			html += '<p class="description">' + escapeHtml(icAIAdmin.messages.queueRetryingIn) + ' <strong>' + escapeHtml(seconds) + 's</strong>.</p>';
			if (upgradeAction) {
				html += '<p><a class="button button-secondary" href="' + escapeHtml(upgradeAction.url) + '">' + escapeHtml(upgradeAction.label) + '</a></p>';
			}
			html += '<p><button type="button" class="button button-secondary ic-ai-preview-retry-now">' + escapeHtml(icAIAdmin.messages.queueRetryNow) + '</button></p>';
			html += '</div>';

			$results.html(html);
		}

		state.timeoutId = window.setTimeout(function () {
			clearQueuedRetry($box, false);
			submitPreviewRequest($box, state.formData, state.jobId);
		}, delayMs);
		state.intervalId = window.setInterval(function () {
			state.remainingMs = Math.max(0, state.remainingMs - 1000);
			render();
		}, 1000);

		$box.data('icAiQueuedRetry', state);
		render();
	}

	function renderRecoveryActions(payload) {
		var html = '<div class="ic-ai-onboarding-inline">';
		var plans = payload && payload.plans ? payload.plans : [];
		var settingsUrl = payload && payload.settings_url ? payload.settings_url : icAIAdmin.settingsUrl;
		var actionUrl = payload && payload.action_settings_url ? payload.action_settings_url : '';
		var actionLabel = payload && payload.action_label ? payload.action_label : icAIAdmin.messages.upgrade;
		var upgradeUrl = payload && payload.upgrade_url ? payload.upgrade_url : '';
		var buyEnhancementsUrl = payload && payload.buy_enhancements_url ? payload.buy_enhancements_url : '';
		var upgradeLabel = payload && payload.upgrade_label ? payload.upgrade_label : icAIAdmin.messages.upgradePlan;
		var buyEnhancementsLabel = payload && payload.buy_enhancements_label ? payload.buy_enhancements_label : icAIAdmin.messages.buyEnhancements;

		html += '<p class="description">' + escapeHtml(payload && payload.message ? payload.message : icAIAdmin.messages.error) + '</p>';
		if (payload && payload.recovery_type === 'enable_ai') {
			html += '<p><a class="button button-primary" href="' + escapeHtml(settingsUrl) + '">' + escapeHtml(icAIAdmin.messages.openSettings) + '</a></p>';
			html += '</div>';

			return html;
		}
		if (payload && payload.recovery_type === 'license_key') {
			if (actionUrl) {
				html += '<p><a class="button button-secondary" href="' + escapeHtml(actionUrl) + '">' + escapeHtml(actionLabel) + '</a></p>';
			}
			html += '<p><a class="button-link" href="' + escapeHtml(settingsUrl) + '">' + escapeHtml(icAIAdmin.messages.openSettings) + '</a></p>';
			html += '</div>';

			return html;
		}
		if (upgradeUrl || buyEnhancementsUrl) {
			if (upgradeUrl) {
				html += '<p><a class="button button-secondary" href="' + escapeHtml(upgradeUrl) + '">' + escapeHtml(upgradeLabel) + '</a></p>';
			}
			if (buyEnhancementsUrl) {
				html += '<p><a class="button button-secondary" href="' + escapeHtml(buyEnhancementsUrl) + '">' + escapeHtml(buyEnhancementsLabel) + '</a></p>';
			}
			html += '<p><a class="button-link" href="' + escapeHtml(settingsUrl) + '">' + escapeHtml(icAIAdmin.messages.openSettings) + '</a></p>';
			html += '</div>';

			return html;
		}
		if (plans.length) {
			html += '<div class="ic-ai-inline-plans">';
			$.each(plans, function (_, plan) {
				if (!plan || !plan.slug) {
					return;
				}

				html += '<div class="ic-ai-inline-plan">';
				html += '<strong>' + escapeHtml(plan.name || plan.slug) + '</strong>';
				if (plan.price != null) {
					html += '<div>' + escapeHtml('$' + Number(plan.price).toFixed(2)) + '</div>';
				}
				html += '<p><a class="button button-primary" href="' + escapeHtml(buildSettingsUrl(plan.slug)) + '">' + escapeHtml(plan.name || plan.slug) + '</a></p>';
				html += '</div>';
			});
			html += '</div>';
		}
		html += '<p><a class="button button-secondary" href="' + escapeHtml(settingsUrl) + '">' + escapeHtml(icAIAdmin.messages.haveKey) + '</a></p>';
		html += '<p><a class="button-link" href="' + escapeHtml(settingsUrl) + '">' + escapeHtml(icAIAdmin.messages.openSettings) + '</a></p>';
		html += '</div>';

		return html;
	}

	function renderQueueableFeedback(payload, fallbackMessage) {
		var upgradeAction = queueableUpgradeAction(payload);
		var message = payload && payload.message ? payload.message : fallbackMessage;

		if (upgradeAction) {
			return renderRecoveryActions(payload);
		}

		return '<p class="notice notice-warning inline">' + escapeHtml(message) + '</p>';
	}

	function normalizeSingleItemQueueablePayload(payload, fallbackMessage) {
		var normalized;
		var message;

		if (!payload || typeof payload !== 'object') {
			return payload;
		}

		normalized = $.extend({}, payload);
		message = normalized.message ? String(normalized.message) : String(fallbackMessage || '');
		normalized.message = message.replace(/\s*The request will retry automatically\.?\s*$/i, '').trim();

		return normalized;
	}

	function renderSinglePreviewQueuedRetry($container, $results, payload, retryCallback) {
		var delayMs = Math.max(1000, Number(payload && payload.retry_after_ms ? payload.retry_after_ms : 0) || (Math.max(1, Number(payload && payload.retry_after ? payload.retry_after : 1)) * 1000));
		var state = {
			remainingMs: delayMs,
			jobId: payload && payload.job_id ? String(payload.job_id) : '',
			retryCallback: retryCallback,
			timeoutId: 0,
			intervalId: 0
		};
		var upgradeAction = queueableUpgradeAction(payload);
		var retryMessage = queueReasonMessage(payload);

		clearSinglePreviewRetry($container);

		function render() {
			var seconds = Math.max(1, Math.ceil(state.remainingMs / 1000));
			var html = '<div class="notice notice-warning inline ic-ai-preview-queued">';

			html += '<p><strong>' + escapeHtml(icAIAdmin.messages.queueTitle) + '</strong></p>';
			html += '<p>' + escapeHtml(payload && payload.message ? payload.message : icAIAdmin.messages.error) + '</p>';
			if (retryMessage) {
				html += '<p class="description">' + escapeHtml(retryMessage) + '</p>';
			}
			html += '<p class="description">' + escapeHtml(icAIAdmin.messages.queueRetryingIn) + ' <strong>' + escapeHtml(seconds) + 's</strong>.</p>';
			if (upgradeAction) {
				html += '<p><a class="button button-secondary" href="' + escapeHtml(upgradeAction.url) + '">' + escapeHtml(upgradeAction.label) + '</a></p>';
			}
			html += '<p><button type="button" class="button button-secondary ic-ai-single-preview-retry-now">' + escapeHtml(icAIAdmin.messages.queueRetryNow) + '</button></p>';
			html += '</div>';

			$results.html(html);
		}

		state.timeoutId = window.setTimeout(function () {
			clearSinglePreviewRetry($container);
			state.retryCallback(state.jobId);
		}, delayMs);
		state.intervalId = window.setInterval(function () {
			state.remainingMs = Math.max(0, state.remainingMs - 1000);
			render();
		}, 1000);

		$container.data('icAiSinglePreviewRetry', state);
		render();
	}

	function applyTaxonomy(fieldKey, config, value) {
		return $.post(icAIAdmin.ajaxUrl, {
			action: 'ic_ai_apply_taxonomy_terms',
			nonce: icAIAdmin.nonce,
			target_key: targetKey(),
			object_id: icAIAdmin.postId,
			field_key: fieldKey,
			paths: value,
			review_context: reviewScreen() ? 1 : 0
		}).done(function (response) {
			if (!response || !response.success || !response.data || !response.data.terms) {
				return;
			}

			$.each(response.data.terms, function (_, term) {
				var checkboxId = '#in-' + config.taxonomy + '-' + term.term_id;
				var $checkbox = $(checkboxId);
				var listSelector = '#' + config.taxonomy + 'checklist, #' + config.taxonomy + 'checklist-pop';

				if ($checkbox.length) {
					$checkbox.prop('checked', true).trigger('change');
					return;
				}

				var $list = $(listSelector).first();

				if ($list.length) {
					$list.append(
						'<li><label class="selectit"><input type="checkbox" checked="checked" id="in-' +
							escapeHtml(config.taxonomy) + '-' + escapeHtml(term.term_id) +
							'" name="tax_input[' + escapeHtml(config.taxonomy) + '][]" value="' +
							escapeHtml(term.term_id) + '" /> ' + escapeHtml(term.name) + '</label></li>'
					);
				}
			});
		});
	}

	function applyMeta(fieldKey, config, value) {
		var handled = applyEditorAdapter(config, value);
		if (!handled) {
			applyEditorValue(config, value);
		}
		if (window.CustomEvent && document.dispatchEvent) {
			document.dispatchEvent(new CustomEvent('ic_ai_custom_meta_applied', {
				detail: { fieldKey: fieldKey, value: value }
			}));
		}

		return $.Deferred().resolve();
	}

	function applyField(fieldKey, config, value) {
		var requests = [];

		if ('taxonomy' === config.type) {
			return applyTaxonomy(fieldKey, config, value);
		}

		if (config.editor && config.editor.adapter || 'custom_meta' === config.type) {
			return applyMeta(fieldKey, config, value);
		}

		if ('group' === config.type && config.group_fields) {
			$.each(config.group_fields, function (groupKey, groupField) {
				if (value && Object.prototype.hasOwnProperty.call(value, groupKey)) {
					requests.push(applyField(groupKey, groupField, value[groupKey]));
				}
			});

			return requests.length ? $.when.apply($, requests) : $.Deferred().resolve();
		}

		if ('post_field' === config.type) {
			value = normalizePostContentBlocks(config, value);
			applyGutenbergPostFieldAdapter(config, value);
			applyEditorValue(config, value);
			return $.Deferred().resolve();
		}

		applyEditorValue(config, value);

		return $.Deferred().resolve();
	}

	// Source document sidebar (documents plans only). Every string comes from the
	// server view model (icAIAdmin.sourceDocument / AJAX `source`); nothing is worded here.
	function sourceConfig() {
		return icAIAdmin.sourceDocument && typeof icAIAdmin.sourceDocument === 'object' ? icAIAdmin.sourceDocument : null;
	}

	function sourceBox($box) {
		return !!($box && $box.length && String($box.attr('data-source') || '') === '1' && sourceConfig());
	}

	// Edit-screen form data. The block editor has no #post form: a docs box then sends its meta box forms.
	function editorFormData($box) {
		if ($('#post').length) {
			return $('#post').serialize();
		}
		if (sourceBox($box) && $('form[class*="metabox-location-"]').length) {
			return $('form[class*="metabox-location-"]').serialize();
		}
		return $('#edittag').serialize();
	}

	function sourceText(key) {
		var config = sourceConfig();

		return config && config.messages && config.messages[key] ? String(config.messages[key]) : '';
	}

	// Attribute-safe escaping (escapeHtml() leaves quotes as they are).
	function sourceAttr(value) {
		return escapeHtml(value).replace(/"/g, '&quot;').replace(/'/g, '&#039;');
	}

	function sourceActionHtml(action, label, extra) {
		return '<button type="button" class="button-link ic-ai-source-link" data-action="' + sourceAttr(action) + '"' + (extra || '') + '>' + escapeHtml(label) + '</button>';
	}

	function sourceJoinActions(parts) {
		return parts.join('<span class="ic-ai-source-sep" aria-hidden="true"> · </span>');
	}

	function sourceMessageHtml(message, view) {
		var kinds = { ok: 'ok', warning: 'warning', info: 'info', error: 'error' };
		var kind = message && kinds[message.kind] ? kinds[message.kind] : 'warning';
		var links = [];
		var buy = '';
		var html;

		if (!message || typeof message !== 'object') {
			return '';
		}
		html = '<div class="ic-ai-source-msg ic-ai-source-msg-' + kind + '">';
		if (message.head) {
			html += '<p class="ic-ai-source-msg-head"><span class="ic-ai-source-msg-icon" aria-hidden="true">' + escapeHtml(message.icon || '') + '</span>' + escapeHtml(message.head) + '</p>';
		}
		$.each(Array.isArray(message.lines) ? message.lines : [], function (_, line) {
			html += '<p>' + escapeHtml(line) + '</p>';
		});
		if (message.free && view && view.freeText) {
			html += '<p class="ic-ai-source-free">' + escapeHtml(view.freeText) + '</p>';
		}
		$.each(Array.isArray(message.actions) ? message.actions : [], function (_, action) {
			if (!action || !action.label) {
				return;
			}
			if ('buy' === action.type) {
				if (safeNavigationUrl(action.url)) {
					buy = '<p class="ic-ai-source-buy"><a class="button button-secondary" href="' + sourceAttr(safeNavigationUrl(action.url)) + '">' + escapeHtml(action.label) + '</a></p>';
				}
				return;
			}
			// OQ-F: review-page actions with an href (Choose another PDF -> edit screen) are plain links.
			if (action.href && safeNavigationUrl(action.href)) {
				links.push('<a class="ic-ai-source-link" href="' + sourceAttr(safeNavigationUrl(action.href)) + '">' + escapeHtml(action.label) + '</a>');
				return;
			}
			links.push(sourceActionHtml(action.type, action.label, action.selector ? ' data-selector="' + sourceAttr(action.selector) + '"' : ''));
		});
		if (links.length) {
			html += '<p class="ic-ai-source-acts">' + sourceJoinActions(links) + '</p>';
		}

		return html + '</div>' + buy;
	}

	function sourceCostHtml(text) {
		return '<span class="ic-ai-credit-usage">' + creditUsageContentHtml(text) + '</span>';
	}

	var sourcePrivacyCount = 0;

	// SOURCE-PHASE6: the "How the PDF is handled" toggle of a card and its details block (closed unless open).
	function sourcePrivacyHtml(privacy, open) {
		var id = 'ic-ai-source-privacy-' + (++sourcePrivacyCount);
		var lines = '';

		$.each(Array.isArray(privacy.lines) ? privacy.lines : [], function (_, line) {
			lines += '<p>' + escapeHtml(line) + '</p>';
		});

		return {
			link: '<button type="button" class="button-link ic-ai-source-link ic-ai-source-privacy-toggle" data-action="privacy" aria-expanded="' + (open ? 'true' : 'false') + '" aria-controls="' + sourceAttr(id) + '">' + escapeHtml(open ? (privacy.hide || '') : (privacy.label || '')) + '</button>',
			details: '<div class="ic-ai-source-privacy" id="' + sourceAttr(id) + '"' + (open ? '' : ' hidden') + '>' + lines + '</div>'
		};
	}

	// The PDF card of a view (sidebar box and review panel).
	function sourceCardHtml(view, readAgain, busy, privacyOpen) {
		var card = view.card;
		var links = [];
		var privacy = card.privacy && !busy ? sourcePrivacyHtml(card.privacy, !!privacyOpen) : null;
		var panel;

		if (!busy) {
			$.each(Array.isArray(card.links) ? card.links : [], function (_, link) {
				if (readAgain && 'readAgain' === link.action) {
					return;
				}
				links.push(sourceActionHtml(link.action, link.label));
			});
		}
		panel = '<div class="ic-ai-source-card">';
		panel += '<div class="ic-ai-source-card-top"><span class="ic-ai-source-tag" aria-hidden="true">' + escapeHtml(card.tag || '') + '</span>';
		panel += '<span class="ic-ai-source-filename">' + escapeHtml(card.filename || '') + '</span>';
		if (busy) {
			panel += '<span class="ic-ai-source-badge ic-ai-source-badge-bl">' + escapeHtml(sourceText('badgeReading')) + '</span>';
		} else if (card.badge) {
			panel += '<span class="ic-ai-source-badge ic-ai-source-badge-' + sourceAttr(card.badge.tone || 'n') + '">' + escapeHtml(card.badge.text || '') + '</span>';
		}
		panel += '</div>';
		if (links.length) {
			panel += '<p class="ic-ai-source-links">' + sourceJoinActions(links) + '</p>';
		}
		if (card.hint && !busy && !view.message && !view.notice) {
			panel += '<p class="ic-ai-source-hint">' + escapeHtml(card.hint) + (privacy ? ' ' + privacy.link : '') + '</p>';
		} else if (privacy) {
			panel += '<p class="ic-ai-source-hint">' + privacy.link + '</p>';
		}

		return panel + '</div>' + (privacy ? privacy.details : '');
	}

	function sourceMarkHtml(item) {
		if (!item || ('same' !== item.mark && 'different' !== item.mark)) {
			return '';
		}

		return ' <span class="ic-ai-source-mark ic-ai-source-mark-' + item.mark + '"><span aria-hidden="true">' + ('same' === item.mark ? '\u2713' : '\u2717') + '</span> ' + escapeHtml(item.markText || '') + '</span>';
	}

	// Identifier table: compare (G) and the review page's matched panel.
	function sourceIdTableHtml(head, rows) {
		var html = '<table class="ic-ai-source-idt"><thead><tr>';

		$.each(Array.isArray(head) ? head : [], function (_, cell) {
			html += '<th scope="col">' + escapeHtml(cell || '') + '</th>';
		});
		html += '</tr></thead><tbody>';
		$.each(Array.isArray(rows) ? rows : [], function (_, row) {
			html += '<tr><th scope="row">' + escapeHtml(row.label || '') + '</th><td>' + escapeHtml(row.product || '') + '</td><td>' + escapeHtml(row.pdf || '') + sourceMarkHtml(row) + '</td></tr>';
		});

		return html + '</tbody></table>';
	}

	// A card identifier; a same/different mark stays on one line with the value it marks.
	function sourcePickIdHtml(id) {
		var text = String(id.text || '');
		var mark = sourceMarkHtml(id);
		var cut = text.lastIndexOf(' ');

		if (!mark) {
			return escapeHtml(text);
		}

		return escapeHtml(text.slice(0, cut + 1)) + '<span class="ic-ai-source-keep">' + escapeHtml(text.slice(cut + 1)) + mark + '</span>';
	}

	// Decision of a PDF that wasn't used: compare (G) or pick a product (H, I).
	function sourceDecisionHtml(decision) {
		var html;

		if (!decision || typeof decision !== 'object') {
			return '';
		}
		html = '<div class="ic-ai-source-dec ic-ai-source-dec-' + ('pick' === decision.kind ? 'pick' : 'compare') + '">';
		html += '<p class="ic-ai-source-dec-title">' + escapeHtml(decision.title || '') + '</p>';
		if ('pick' === decision.kind) {
			html += '<p class="ic-ai-source-pid">' + escapeHtml(decision.product || '') + '</p>';
			$.each(Array.isArray(decision.cards) ? decision.cards : [], function (_, card) {
				var ids = [];

				$.each(Array.isArray(card.ids) ? card.ids : [], function (_, id) {
					ids.push(sourcePickIdHtml(id));
				});
				html += '<label class="ic-ai-source-pick"><input type="radio" name="ic-ai-source-pick" value="' + sourceAttr(card.groupId || '') + '" data-use-label="' + sourceAttr(card.useLabel || '') + '" data-foot="' + sourceAttr(card.foot || '') + '" />';
				html += '<span><span class="ic-ai-source-pick-name">' + escapeHtml(card.name || '') + '</span><span class="ic-ai-source-pick-ids">' + ids.join(decision.lines ? '<br>' : ' \u00b7 ') + '</span></span></label>';
			});
			html += '<p class="ic-ai-source-btns"><button type="button" class="button button-small ic-ai-source-use" data-action="' + ('checkPick' === decision.action ? 'checkPick' : 'usePick') + '" disabled="disabled">' + escapeHtml(decision.button || '') + '</button></p>';
			html += '<p class="ic-ai-source-dec-foot">' + escapeHtml(decision.foot || '') + '</p>';
			return html + '</div>';
		}
		html += sourceIdTableHtml(decision.head, decision.rows);
		if (decision.foot) {
			html += '<p class="ic-ai-source-dec-foot">' + escapeHtml(decision.foot) + '</p>';
		}
		$.each(Array.isArray(decision.actions) ? decision.actions : [], function (_, action) {
			if (action.href && safeNavigationUrl(action.href)) {
				// OQ-F: review-page Choose another PDF links to the edit screen.
				html += '<div class="ic-ai-source-opt"><a class="button button-small" href="' + sourceAttr(safeNavigationUrl(action.href)) + '">' + escapeHtml(action.label || '') + '</a>';
			} else {
				html += '<div class="ic-ai-source-opt"><button type="button" class="button button-small" data-action="' + sourceAttr(action.type || '') + '">' + escapeHtml(action.label || '') + '</button>';
			}
			html += '<span class="ic-ai-source-opt-cost">' + escapeHtml(action.cost || '') + '</span></div>';
		});

		return html + '</div>';
	}

	// One blue button per docs box (boxes with a PDF card only): the decision's first
	// button, else Apply when suggestions are listed, else the main button.
	function applySourceHierarchy($box) {
		var view = $box.data('icAiSourceView');
		var $main = $box.find('.ic-ai-source-main');
		var $apply = $box.find('.ic-ai-apply-selected');
		var $decision = $box.find('.ic-ai-source-decision .ic-ai-source-dec');
		var $questions = $box.find('.ic-ai-question-next, .ic-ai-question-refine-confirm');
		var $checkApply = $box.find('.ic-ai-source-decision .ic-ai-check-apply');

		if (!sourceBox($box) || !view || !view.card) {
			if (sourceBox($box)) {
				$questions.removeClass('button-secondary').addClass('button-primary');
			}
			return;
		}
		$questions.removeClass('button-primary').addClass('button-secondary');
		// SOURCE-PHASE7B: Check against PDF is always white; an open check panel with Apply makes that Apply the blue one.
		$box.find('.ic-ai-source-check-button').removeClass('button-primary').addClass('button-secondary');
		if ($checkApply.length) {
			$main.add($apply).add($decision.find('.button')).removeClass('button-primary').addClass('button-secondary');
			$checkApply.removeClass('button-secondary').addClass('button-primary');
		} else if ($decision.length) {
			$main.add($apply).removeClass('button-primary').addClass('button-secondary');
			$decision.find('.button').removeClass('button-primary').addClass('button-secondary').first().removeClass('button-secondary').addClass('button-primary');
		} else if ($box.find('.ic-ai-preview-results .ic-ai-preview-field').length) {
			$apply.removeClass('button-secondary').addClass('button-primary');
			$main.removeClass('button-primary').addClass('button-secondary');
		} else {
			$main.removeClass('button-secondary').addClass('button-primary');
		}
	}

	// Renders one docs box from a server view. opts.readAgain = state F, opts.busy = state D.
	function renderSourceView($box, view, opts) {
		var options = opts || {};
		var readAgain = !!(options.readAgain && view && view.readAgain);
		var busy = !!options.busy;
		var checkBusy = !!options.checkBusy;
		var panel = '';
		var message = '';
		var decision = '';
		var checkPanel;
		var $decision;

		if (!view || typeof view !== 'object') {
			return;
		}
		checkPanel = sourceCheckPanelState($box, view);
		$box.find('.ic-ai-source-check').remove();
		$box.data('icAiSourceView', view).data('icAiSourceReadAgain', readAgain);
		if (view.lead) {
			$box.find('.ic-ai-source-lead').text(view.lead);
		}
		if (view.card) {
			panel = sourceCardHtml(view, readAgain, busy, !!$box.data('icAiSourcePrivacyOpen'));
		} else if (view.drop) {
			panel = '<button type="button" class="ic-ai-source-drop" data-action="choose"><span class="ic-ai-source-drop-title"><span aria-hidden="true">+ </span>' + escapeHtml(view.drop.title || '') + '</span><span class="ic-ai-source-drop-hint">' + escapeHtml(view.drop.hint || '') + '</span></button>';
		}
		$box.find('.ic-ai-source-notice').html(view.notice ? sourceMessageHtml(view.notice, view) : '');
		$box.find('.ic-ai-source-panel').html(panel);
		$box.find('.ic-ai-source-main').text(readAgain ? view.readAgain.label : (view.button ? view.button.label : '')).prop('disabled', busy);
		$box.find('.ic-ai-source-cost').html(sourceCostHtml(readAgain ? view.readAgain.cost : view.cost));
		$box.find('.ic-ai-source-cancel').remove();
		if (readAgain && !busy) {
			$box.find('.ic-ai-source-cost').after('<p class="ic-ai-source-cancel">' + sourceActionHtml('cancel', sourceText('cancel')) + '</p>');
		}
		if (busy) {
			message = '<p class="ic-ai-source-progress"><span class="ic-ai-source-spinner" aria-hidden="true"></span>' + escapeHtml(sourceText('progress')) + '</p>';
		} else if (checkBusy && view.check) {
			// B: checking; the reading line only when the PDF is read first.
			decision = '<p class="ic-ai-source-progress"><span class="ic-ai-source-spinner" aria-hidden="true"></span>' + escapeHtml(view.check.progress || '') + '</p>';
			if ('extract' === view.check.operation && view.check.reading) {
				decision += '<p class="ic-ai-check-reading">' + escapeHtml(view.check.reading) + '</p>';
			}
		} else if (checkPanel) {
			// An open check panel replaces a Phase 5 decision in the slot above the buttons.
			decision = sourceCheckPanelHtml(checkPanel, view);
		} else if (view.decision) {
			// A decision shows its message above it, before the main button.
			decision = (view.message ? sourceMessageHtml(view.message, view) : '') + sourceDecisionHtml(view.decision);
		} else if (options.checkMessage && view.message) {
			// G, N and errors of a check show in the same slot as its results.
			decision = sourceMessageHtml(view.message, view);
		} else if (view.message) {
			message = sourceMessageHtml(view.message, view);
		}
		$decision = $box.find('.ic-ai-source-decision');
		if (decision && !$decision.length) {
			$decision = $('<div class="ic-ai-source-decision"></div>').insertBefore($box.find('.ic-ai-source-action').first());
		}
		$decision.html(decision);
		$box.find('.ic-ai-source-message').html(message);
		if (view.check && view.card) {
			$box.find('.ic-ai-source-action').first().prop('hidden', checkBusy).after(sourceCheckRowHtml(view.check));
			$box.find('.ic-ai-source-check').prop('hidden', checkBusy);
			sourceCheckButtonState($box, busy || checkBusy);
		} else {
			$box.find('.ic-ai-source-action').first().prop('hidden', false);
		}
		applySourceHierarchy($box);
		applySitePause($box);
	}

	// SITE-ADDRESS: while the service refuses this site's changed address, every AI action of the box stays disabled.
	function applySitePause($box) {
		if (!$box.attr('data-ic-ai-site-paused')) {
			return;
		}
		$box.find('.ic-ai-preview-button, .ic-ai-source-main, .ic-ai-source-check-button, [data-action="readAgain"]').prop('disabled', true);
	}

	// SITE-ADDRESS: shows the server-rendered pause block (A or A2) in every AI box and disables its actions.
	function pauseForSiteAddress(html) {
		$('.ic-ai-metabox').each(function () {
			var $box = $(this);
			var $block = $(html);

			$box.attr('data-ic-ai-site-paused', '1');
			if ($box.find('.ic-ai-site-address').length) {
				$box.find('.ic-ai-site-address').replaceWith($block);
			} else {
				$block.insertAfter($box.children('p').first());
			}
			$box.find('.ic-ai-preview-results, .ic-ai-source-message').empty();
			applySitePause($box);
		});
	}

	// SOURCE-PHASE7B: the "Check against PDF" row; JS adds it after the main action row, never the server markup.
	function sourceCheckRowHtml(check) {
		return '<div class="ic-ai-source-check"><button type="button" class="button button-secondary ic-ai-source-check-button" data-action="check">' + escapeHtml(check.label || '') + '</button>' +
			'<p class="ic-ai-source-cost">' + sourceCostHtml(check.cost || '') + '</p></div>';
	}

	// The open check panel of a render: a new view's panel opens it; the same view keeps it; any other view closes it.
	function sourceCheckPanelState($box, view) {
		var check = view && view.check && view.card ? view.check : null;
		var retry;

		if (!check) {
			$box.removeData('icAiSourceCheckPanel');
			return null;
		}
		if (view !== $box.data('icAiSourceView')) {
			if (check.panel && typeof check.panel === 'object') {
				$box.data('icAiSourceCheckPanel', check.panel);
			} else {
				$box.removeData('icAiSourceCheckPanel');
			}
			retry = Number(check.retryAfterMs || 0);
			if (retry > 0) {
				// G: disabled until the limit allows another check.
				$box.data('icAiSourceCheckUntil', Math.max(Number($box.data('icAiSourceCheckUntil') || 0), Date.now() + retry));
				window.clearTimeout($box.data('icAiSourceCheckTimer'));
				$box.data('icAiSourceCheckTimer', window.setTimeout(function () {
					$box.removeData('icAiSourceCheckTimer');
					sourceCheckButtonState($box, !!$box.data('icAiSourceBusy') || !!$box.data('icAiSourceCheckBusy'));
				}, retry));
			}
		}

		return $box.data('icAiSourceCheckPanel') || null;
	}

	function sourceCheckButtonState($box, busy) {
		var until = Number($box.data('icAiSourceCheckUntil') || 0);

		$box.find('.ic-ai-source-check-button').prop('disabled', !!busy || Date.now() < until);
	}

	// A value with an optional bold part (the "Keep %s (this product)" radio keeps the product's value bold).
	function sourceCheckStrongHtml(text, value) {
		var full = String(text || '');
		var part = String(value || '');
		var at = part ? full.indexOf(part) : -1;

		if (at < 0) {
			return escapeHtml(full);
		}

		return escapeHtml(full.slice(0, at)) + '<strong>' + escapeHtml(part) + '</strong>' + escapeHtml(full.slice(at + part.length));
	}

	function sourceCheckValsHtml(item, labels, strong) {
		return '<div class="ic-ai-check-vals"><span class="ic-ai-check-k">' + escapeHtml(labels.product || '') + '</span><span>' + escapeHtml(item.current || '') + '</span>' +
			'<span class="ic-ai-check-k">' + escapeHtml(labels.pdf || '') + '</span><span' + (strong ? ' class="ic-ai-check-pv"' : '') + '>' + escapeHtml(item.pdf || '') + '</span></div>';
	}

	function sourceCheckNameHtml(item) {
		return '<p class="ic-ai-check-name"><strong>' + escapeHtml(item.label || item.key || '') + '</strong>' + (item.tag ? ' <span class="ic-ai-source-tag-sm">' + escapeHtml(item.tag) + '</span>' : '') + '</p>';
	}

	// One result card: replace (never preselected), fill (ticked), several values (keep, leave or this product's PDF value preselected) or check yourself (read-only).
	function sourceCheckCardHtml(item, type, labels) {
		var key = String(item.key || '');
		var on = 'replace' === type && item.control && item.control.checked;
		var html = '<div class="ic-ai-check-card' + ('replace' === type || 'several' === type ? ' is-diff' : '') + (on ? ' is-on' : '') + '" data-key="' + sourceAttr(key) + '" data-type="' + sourceAttr(type) + '">';
		var name = 'ic-ai-check-choice-' + key;
		var keep;
		var options;
		var same = false;

		html += sourceCheckNameHtml(item);
		if ('several' === type) {
			html += '<span class="ic-ai-source-evidence">' + escapeHtml(item.line || '') + '</span>';
			options = Array.isArray(item.options) ? item.options : [];
			$.each(options, function (_, option) {
				same = same || !!(option && option.same);
			});
			if (!same) {
				keep = item.keep && typeof item.keep === 'object' ? sourceCheckStrongHtml(item.keep.text, item.keep.value) : escapeHtml(item.leave || '');
				html += '<label class="ic-ai-source-option"><input type="radio" name="' + sourceAttr(name) + '" value="" checked="checked" /> <span>' + keep + '</span></label>';
			}
			$.each(options, function (index, option) {
				var shown = String(option.display != null ? option.display : option.value);

				// This product's value is one of the PDF values: that option keeps it (value ""), marked and preselected.
				html += option.same ? '<label class="ic-ai-source-option"><input type="radio" name="' + sourceAttr(name) + '" value="" checked="checked" /> <span>' + sourceCheckStrongHtml(option.text || shown, shown) + ' ' + sourceEvidenceHtml(option.evidence) + '</span></label>' :
					'<label class="ic-ai-source-option"><input type="radio" name="' + sourceAttr(name) + '" value="' + index + '" /> <span><strong>' + escapeHtml(shown) + '</strong> ' + sourceEvidenceHtml(option.evidence) + '</span></label>';
			});
			return html + '</div>';
		}
		html += sourceCheckValsHtml(item, labels, 'manual' !== type);
		html += sourceEvidenceHtml(item.evidence);
		if ('manual' === type) {
			return html + '<div class="ic-ai-check-why">' + escapeHtml(item.why || '') + '</div></div>';
		}
		html += '<label class="ic-ai-check-rep"><input type="checkbox" class="ic-ai-check-toggle" data-key="' + sourceAttr(key) + '"' + (item.control && item.control.checked ? ' checked="checked"' : '') + ' /> <span>' + escapeHtml(item.control ? item.control.label || '' : '') + '</span></label>';
		if (item.will) {
			html += '<div class="ic-ai-check-will"' + (on ? '' : ' hidden') + '>' + escapeHtml(item.will) + '</div>';
		}

		return html + '</div>';
	}

	// SOURCE-PHASE7B: the check results (C, E), a different product (F) or several products (H, I).
	function sourceCheckPanelHtml(panel, view) {
		var labels = panel.labels && typeof panel.labels === 'object' ? panel.labels : {};
		var html = '<div class="ic-ai-check-panel ic-ai-check-panel-' + sourceAttr(String(panel.kind || 'C').toLowerCase()) + '">';

		html += panel.message ? sourceMessageHtml(panel.message, view) : '';
		html += panel.decision ? sourceDecisionHtml(panel.decision) : '';
		$.each(Array.isArray(panel.sections) ? panel.sections : [], function (_, section) {
			html += '<p class="ic-ai-source-section">' + escapeHtml(section.title || '') + ' <span class="ic-ai-check-count">(' + escapeHtml(String(section.count || 0)) + ')</span></p>';
			$.each(Array.isArray(section.items) ? section.items : [], function (_, item) {
				html += sourceCheckCardHtml(item, String(section.type || item.type || ''), labels);
			});
		});
		$.each(Array.isArray(panel.lists) ? panel.lists : [], function (_, list) {
			html += '<p class="ic-ai-source-section">' + escapeHtml(list.title || '') + ' <span class="ic-ai-check-count">(' + escapeHtml(String(list.count || 0)) + ')</span></p>';
			html += '<p class="ic-ai-check-list">' + escapeHtml(list.items || '') + '</p>';
		});
		$.each(Array.isArray(panel.notes) ? panel.notes : [], function (_, note) {
			// D: one warning line per field that was edited after the check.
			html += '<p class="ic-ai-check-skip">' + escapeHtml(note) + '</p>';
		});
		if (panel.apply && panel.apply.label) {
			html += '<p class="ic-ai-check-btns"><button type="button" class="button ic-ai-check-apply" data-action="checkApply">' + escapeHtml(panel.apply.label) + '</button></p>';
			html += '<p class="ic-ai-check-cost">' + sourceCostHtml(panel.apply.cost || '') + '</p>';
		}

		return html + '</div>';
	}

	// C2: ticking a replacement marks its card and shows what will change; a PDF value picked for several values marks its card.
	function sourceCheckToggled($input) {
		var $card = $input.closest('.ic-ai-check-card');

		if ($input.is(':checkbox')) {
			if ('replace' === String($card.attr('data-type') || '')) {
				$card.toggleClass('is-on', $input.prop('checked'));
				$card.find('.ic-ai-check-will').prop('hidden', !$input.prop('checked'));
			}
			return;
		}
		$card.toggleClass('is-on', '' !== String($card.find('input[type="radio"]:checked').val() || ''));
	}

	// Check against PDF: classify with the stored facts (no file) or extract; polls a 202 job, never retries itself.
	function startSourceCheck($box, jobId) {
		var view = $box.data('icAiSourceView');
		var polls = Number($box.data('icAiSourceCheckPolls') || 0);
		var data;
		var failed = function (message) {
			$box.removeData('icAiSourceCheckBusy').removeData('icAiSourceCheckPolls');
			renderSourceView($box, $box.data('icAiSourceView'));
			$box.find('.ic-ai-source-decision').html('<p class="notice notice-error inline">' + escapeHtml(message || icAIAdmin.messages.error) + '</p>');
			applySourceHierarchy($box);
		};

		if (!view || !view.check) {
			return;
		}
		if (!jobId) {
			if (window.tinymce) {
				tinymce.triggerSave();
			}
			polls = 0;
			$box.data('icAiSourceCheckForm', editorFormData($box));
		}
		$box.data('icAiSourceCheckBusy', true).data('icAiSourceCheckPolls', polls);
		$box.removeData('icAiSourceCheckPanel');
		renderSourceView($box, view, { checkBusy: true });
		data = {
			action: 'ic_ai_source_check',
			nonce: icAIAdmin.nonce,
			target_key: targetKey($box.data('target-key')),
			object_id: icAIAdmin.postId,
			form_data: String($box.data('icAiSourceCheckForm') || ''),
			expected_credits: Number(view.check.predicted) || 0
		};
		if (jobId) {
			data.job_id = jobId;
		}

		return $.post(icAIAdmin.ajaxUrl, data).done(function (response) {
			var payload = response && response.success && response.data ? response.data : null;

			if (payload && payload.pending && payload.job_id) {
				if (polls >= 60) {
					failed();
					return;
				}
				$box.data('icAiSourceCheckPolls', polls + 1);
				window.setTimeout(function () {
					startSourceCheck($box, String(payload.job_id));
				}, Math.max(1, Number(payload.poll_after) || 2) * 1000);
				return;
			}
			if (!payload || !payload.source) {
				failed();
				return;
			}
			$box.removeData('icAiSourceCheckBusy').removeData('icAiSourceCheckPolls');
			renderSourceView($box, payload.source);
		}).fail(function (xhr) {
			var body = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;
			var next = body && body.source ? body.source : null;

			if (!next || !body.source_error) {
				if (next) {
					renderSourceView($box, next);
				}
				failed(body && body.message ? body.message : '');
				return;
			}
			$box.removeData('icAiSourceCheckBusy').removeData('icAiSourceCheckPolls');
			renderSourceView($box, $.extend({}, next, 'L' === body.source_error.state ? { notice: body.source_error } : { message: body.source_error }), { checkMessage: true });
		});
	}

	// SOURCE-PHASE7B: Apply selected changes (0 credits). Only keys and option indexes are sent; the server
	// takes the values from the stored facts, re-checks each field against the form and answers with D.
	// One content-free feedback event per successful Apply click that showed PDF facts: one POST, never
	// retried, sent only when the service takes them. done() runs after the response or after 2000 ms.
	function sendSourceFeedback(params, done) {
		var called = false;
		var data = sourceFeedbackData(params);
		var finish = function () {
			if (!called) {
				called = true;
				if ('function' === typeof done) {
					done();
				}
			}
		};

		if (!data) {
			finish();
			return;
		}
		window.setTimeout(finish, 2000);
		$.post(icAIAdmin.ajaxUrl, $.extend({ nonce: icAIAdmin.nonce }, data)).always(finish);
	}

	// The POST body of one feedback event without the nonce, or null when nothing is sent.
	function sourceFeedbackData(params) {
		if (!((icAIAdmin.sourceDocument && icAIAdmin.sourceDocument.feedback) || (icAIAdmin.bulkCheck && icAIAdmin.bulkCheck.feedback)) || !params || !params.decisions || $.isEmptyObject(params.decisions)) {
			return null;
		}

		return {
			action: 'ic_ai_source_feedback',
			target_key: params.targetKey,
			object_id: params.objectId,
			operation: params.operation,
			surface: params.surface,
			decisions: params.decisions,
			statuses: params.statuses || {}
		};
	}

	// Bulk check feedback queue: Apply stores the events in sessionStorage and opens the next page at once;
	// every admin page that loads this file sends them after window load, at most 3 at once. An entry is
	// removed when its request gets an answer. One that a reload cut off is sent once more, then dropped.
	// Entries are bound to the user and the site and dropped after one hour. Without storage there is no feedback.
	var feedbackQueueKey = 'icAiSourceFeedbackQueue';
	var feedbackQueueUnloading = false;

	function feedbackQueueUser() {
		return window.userSettings && window.userSettings.uid && '0' !== String(window.userSettings.uid) ? String(window.userSettings.uid) : '';
	}

	function readFeedbackQueue() {
		var raw = window.sessionStorage.getItem(feedbackQueueKey);
		var list;

		try {
			list = raw ? JSON.parse(raw) : [];
		} catch (e) {
			list = [];
		}

		return Array.isArray(list) ? list : [];
	}

	function writeFeedbackQueue(list) {
		if (list.length) {
			window.sessionStorage.setItem(feedbackQueueKey, JSON.stringify(list));
		} else {
			window.sessionStorage.removeItem(feedbackQueueKey);
		}
	}

	// Entries of this user, younger than one hour and sent at most once before.
	function liveFeedbackQueue(list, user) {
		var now = Date.now();

		return list.filter(function (entry) {
			return entry && 'object' === typeof entry && 'string' === typeof entry.id && entry.user === user && 'number' === typeof entry.time && entry.time <= now + 60000 && now - entry.time < 3600000 && 'number' === typeof entry.tries && entry.tries < 2 && entry.data && 'object' === typeof entry.data;
		});
	}

	// Adds the events of one Apply to the stored queue (merged with what is still waiting).
	function queueSourceFeedback(paramsList) {
		var user = feedbackQueueUser();
		var now = Date.now();
		var add = [];

		if (!user) {
			return;
		}
		paramsList.forEach(function (params, index) {
			var data = sourceFeedbackData(params);

			if (data) {
				add.push({ id: now.toString(36) + '-' + index + '-' + Math.random().toString(36).slice(2, 10), user: user, site: String(icAIAdmin.ajaxUrl || ''), time: now, tries: 0, data: data });
			}
		});
		if (!add.length) {
			return;
		}
		try {
			writeFeedbackQueue(liveFeedbackQueue(readFeedbackQueue(), user).concat(add));
		} catch (e) {
			// Storage blocked or full: the feedback is skipped.
		}
	}

	// Changes or removes (change returns null) one stored entry; false when storage fails or the entry is gone.
	function updateFeedbackEntry(id, change) {
		var found = false;
		var list;

		try {
			list = readFeedbackQueue().reduce(function (out, entry) {
				var next = entry;

				if (entry && entry.id === id) {
					found = true;
					next = change(entry);
				}
				if (next) {
					out.push(next);
				}
				return out;
			}, []);
			writeFeedbackQueue(list);
		} catch (e) {
			return false;
		}

		return found;
	}

	function sendFeedbackQueue() {
		var user = feedbackQueueUser();
		var site = 'undefined' !== typeof icAIAdmin && icAIAdmin ? String(icAIAdmin.ajaxUrl || '') : '';
		var active = 0;
		var todo;
		var stored;
		var live;
		var next = function () {
			var entry;

			while (todo.length && active < 3 && !feedbackQueueUnloading) {
				entry = todo.shift();
				// Counted before the request, so a reload repeats it at most once.
				if (!updateFeedbackEntry(entry.id, function (item) {
					return $.extend({}, item, { tries: item.tries + 1 });
				})) {
					continue;
				}
				active += 1;
				(function (id) {
					$.post(icAIAdmin.ajaxUrl, $.extend({}, entry.data, { nonce: icAIAdmin.nonce })).done(function () {
						updateFeedbackEntry(id, function () {
							return null;
						});
					}).fail(function (xhr) {
						// No answer (reload or network): kept for one more try on the next page.
						if (!feedbackQueueUnloading && xhr && xhr.status) {
							updateFeedbackEntry(id, function () {
								return null;
							});
						}
					}).always(function () {
						active -= 1;
						next();
					});
				}(entry.id));
			}
		};

		if (!user || !site || !icAIAdmin.nonce || !icAIAdmin.ajaxUrl) {
			return;
		}
		try {
			stored = readFeedbackQueue();
			live = liveFeedbackQueue(stored, user);
			if (live.length !== stored.length) {
				writeFeedbackQueue(live);
			}
		} catch (e) {
			return;
		}
		todo = live.filter(function (entry) {
			return entry.site === site;
		});
		next();
	}

	window.addEventListener('pagehide', function () {
		feedbackQueueUnloading = true;
	});
	if ('complete' === document.readyState) {
		window.setTimeout(sendFeedbackQueue, 0);
	} else {
		window.addEventListener('load', sendFeedbackQueue);
	}

	// Decisions of the PDF facts shown in one check panel: {decisions: key => applied|rejected|kept|skipped, statuses}.
	function sourceCheckDecisions(rows, applied, skipped) {
		var out = { decisions: {}, statuses: {} };

		$.each(rows, function (_, row) {
			var decision = row.picked ? 'applied' : ('several' === row.type ? 'kept' : 'rejected');

			if (row.picked && -1 !== $.inArray(row.key, skipped)) {
				decision = 'skipped';
			} else if (row.picked && applied && -1 === $.inArray(row.key, applied)) {
				return;
			}
			out.decisions[row.key] = decision;
			out.statuses[row.key] = 'replace' === row.type ? 'conflict' : ('several' === row.type ? 'ambiguous' : 'fill');
		});

		return out;
	}

	function applySourceCheck($box) {
		var view = $box.data('icAiSourceView');
		var panel = $box.data('icAiSourceCheckPanel');
		var $slot = $box.find('.ic-ai-source-decision');
		var data;
		var error = function (message) {
			var $where = $box.find('.ic-ai-source-decision');

			($where.length ? $where : $box.find('.ic-ai-source-message')).append('<p class="notice notice-error inline ic-ai-check-error">' + escapeHtml(message || icAIAdmin.messages.error) + '</p>');
		};

		if (!view || !view.check || !panel) {
			return;
		}
		if (window.tinymce) {
			tinymce.triggerSave();
		}
		data = {
			action: 'ic_ai_source_check_apply',
			nonce: icAIAdmin.nonce,
			target_key: targetKey($box.data('target-key')),
			object_id: icAIAdmin.postId,
			context: 'sidebar',
			basis: String(panel.basis || ''),
			form_data: editorFormData($box),
			replace: [],
			fill: [],
			choice: {}
		};
		var rows = [];

		$slot.find('.ic-ai-check-card').each(function () {
			var $card = $(this);
			var key = String($card.attr('data-key') || '');
			var type = String($card.attr('data-type') || '');
			var picked;

			if (!key || 'manual' === type) {
				return;
			}
			if ('several' === type) {
				picked = String($card.find('input[type="radio"]:checked').val() || '');
				data.choice[key] = /^[0-9]+$/.test(picked) ? picked : 'keep';
				rows.push({ key: key, type: type, picked: /^[0-9]+$/.test(picked) });
				return;
			}
			if ($card.find('input.ic-ai-check-toggle').is(':checked')) {
				data[('replace' === type ? 'replace' : 'fill')].push(key);
				rows.push({ key: key, type: type, picked: true });
				return;
			}
			rows.push({ key: key, type: type, picked: false });
		});
		$slot.find('.ic-ai-check-error').remove();
		$slot.find('.ic-ai-check-apply').prop('disabled', true);

		return $.post(icAIAdmin.ajaxUrl, data).done(function (response) {
			var payload = response && response.success && response.data ? response.data : null;
			var requests = [];

			if (!payload || !payload.source) {
				$slot.find('.ic-ai-check-apply').prop('disabled', false);
				error();
				return;
			}
			var applied = [];

			$.each(Array.isArray(payload.apply) ? payload.apply : [], function (_, item) {
				if (item && item.key && item.config) {
					applied.push(String(item.key));
					requests.push(applyField(String(item.key), item.config, item.value));
				}
			});
			$.when.apply($, requests).done(function () {
				renderSourceView($box, payload.source);
				sendSourceFeedback($.extend({
					targetKey: data.target_key,
					objectId: data.object_id,
					operation: 'classify',
					surface: 'sidebar'
				}, sourceCheckDecisions(rows, applied, Array.isArray(payload.skipped_keys) ? payload.skipped_keys.map(String) : [])));
			}).fail(function () {
				renderSourceView($box, payload.source);
				error();
			});
		}).fail(function (xhr) {
			var body = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;

			if (body && body.source) {
				renderSourceView($box, body.source);
			} else {
				$slot.find('.ic-ai-check-apply').prop('disabled', false);
			}
			error(body && body.message ? body.message : '');
		});
	}

	// Source parameters of the next Enhance click in a docs box ({} outside docs mode or without a PDF).
	function sourceRequestParams($box, mode) {
		var view = $box.data('icAiSourceView');
		var readAgain = !!$box.data('icAiSourceReadAgain');

		if (!sourceBox($box) || !view || !view.card) {
			return {};
		}
		if ('skip' === mode) {
			return { source_mode: 'skip', source_intent: 'enhance', source_expected_credits: view.costs ? Number(view.costs.enhance || 1) : 1 };
		}

		return {
			source_mode: '',
			source_intent: readAgain ? 'analyze_again' : (view.button && 'analyze_again' === view.button.intent ? 'analyze_again' : 'enhance'),
			source_expected_credits: Number(readAgain ? view.readAgain.predicted : view.button.predicted) || 0
		};
	}

	function sourceFillConfig($results, fieldKey) {
		var configs = $results.data('aiSourceFills') || {};

		return Object.prototype.hasOwnProperty.call(configs, fieldKey) ? configs[fieldKey] : null;
	}

	function sourcePost($box, action, extra) {
		var view = $box.data('icAiSourceView');

		$box.find('.ic-ai-source-panel :button, .ic-ai-source-main').prop('disabled', true);

		return $.post(icAIAdmin.ajaxUrl, $.extend({
			action: action,
			nonce: icAIAdmin.nonce,
			target_key: targetKey($box.data('target-key')),
			object_id: icAIAdmin.postId
		}, extra || {})).done(function (response) {
			if (response && response.success && response.data && response.data.source) {
				renderSourceView($box, response.data.source);
				return;
			}
			renderSourceView($box, view);
		}).fail(function (xhr) {
			var data = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;
			var next = data && data.source ? data.source : view;

			if (data && data.source_notice && next) {
				next = $.extend({}, next, { notice: data.source_notice });
			}
			if (next) {
				renderSourceView($box, next);
			}
			if (!data || !data.source_notice) {
				$box.find('.ic-ai-source-notice').html('<p class="notice notice-error inline">' + escapeHtml(data && data.message ? data.message : icAIAdmin.messages.error) + '</p>');
			}
		}).always(function () {
			$box.find('.ic-ai-source-panel :button').prop('disabled', false);
			if (!$box.data('icAiSourceBusy')) {
				$box.find('.ic-ai-source-main').prop('disabled', false);
			}
		});
	}

	// Opens the PDF media frame of a docs box or review panel; onSelect(attachmentId) defaults to the sidebar attach.
	function openSourceMedia($box, onSelect) {
		var frame = $box.data('icAiSourceFrame');

		if (!window.wp || !wp.media) {
			return;
		}
		if (!frame) {
			frame = wp.media({
				title: sourceText('addTitle'),
				library: { type: 'application/pdf' },
				multiple: false
			});
			frame.on('select', function () {
				var attachment = frame.state().get('selection').first();

				if (attachment && attachment.get('id')) {
					if (onSelect) {
						onSelect(attachment.get('id'));
						return;
					}
					sourcePost($box, 'ic_ai_source_document_attach', { attachment_id: attachment.get('id') });
				}
			});
			$box.data('icAiSourceFrame', frame);
		}
		frame.open();
	}

	// Use this PDF anyway / Use <name> / Undo in a docs box: no AI call, no credit.
	// context 'check': Check with this PDF anyway / a picked product in the check panel (the response opens C).
	function sourceOverride($box, overrideAction, groupId, context) {
		var view = $box.data('icAiSourceView');
		var $results = $box.find('.ic-ai-preview-results');

		$box.find('.ic-ai-source-decision :button, .ic-ai-source-message :button, .ic-ai-source-main').prop('disabled', true);

		var request = {
			action: 'ic_ai_source_identity_override',
			nonce: icAIAdmin.nonce,
			target_key: targetKey($box.data('target-key')),
			object_id: icAIAdmin.postId,
			override_action: overrideAction,
			group_id: groupId || ''
		};

		if (context) {
			request.context = context;
		}

		return $.post(icAIAdmin.ajaxUrl, request).done(function (response) {
			var payload = $results.data('icAiPayload') || icAIAdmin.savedPreview || null;

			if (!response || !response.success || !response.data || !response.data.source) {
				renderSourceView($box, view);
				$box.find('.ic-ai-source-message').html('<p class="notice notice-error inline">' + escapeHtml(icAIAdmin.messages.error) + '</p>');
				return;
			}
			renderSourceView($box, response.data.source);
			if ('check' !== context && payload && typeof payload === 'object') {
				renderPreviewResults($results, $.extend({}, payload, { source: response.data.source }));
			}
		}).fail(function (xhr) {
			var data = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;

			renderSourceView($box, data && data.source ? data.source : view);
			$box.find('.ic-ai-source-message').html('<p class="notice notice-error inline">' + escapeHtml(icAIAdmin.messages.error) + '</p>');
		}).always(function () {
			$box.find('.ic-ai-source-message :button, .ic-ai-source-main').prop('disabled', false);
			$box.find('.ic-ai-source-decision :button').not('.ic-ai-source-use').prop('disabled', false);
			$box.find('.ic-ai-source-decision .ic-ai-source-use').prop('disabled', !$box.find('.ic-ai-source-decision input[name="ic-ai-source-pick"]:checked').length);
		});
	}

	// Picking a card enables its button, names the product and shows how many fields it fills.
	function sourcePickChanged($input) {
		var $dec = $input.closest('.ic-ai-source-dec');

		$dec.find('.ic-ai-source-pick').removeClass('is-picked');
		$input.closest('.ic-ai-source-pick').addClass('is-picked');
		$dec.find('.ic-ai-source-use').prop('disabled', false).text(String($input.attr('data-use-label') || ''));
		$dec.find('.ic-ai-source-dec-foot').text(String($input.attr('data-foot') || ''));
	}

	// Renders the source view (and a mapped source error) of a clarifying-answers response in its metabox.
	function renderSourceResponseView($box, data) {
		var view;

		if (!$box || !$box.length || !sourceBox($box) || !data || !data.source) {
			return;
		}
		view = data.source;
		if (data.source_error) {
			view = $.extend({}, view, 'L' === data.source_error.state ? { notice: data.source_error } : { message: data.source_error });
		}
		renderSourceView($box, view);
	}

	function startSourceEnhance($box, mode) {
		var formData;

		if (window.tinymce) {
			tinymce.triggerSave();
		}
		formData = editorFormData($box);
		$box.data('icAiSourceParams', sourceRequestParams($box, mode));
		clearQueuedRetry($box, false);
		submitPreviewRequest($box, formData);
	}

	function bindSourceInteractions() {
		$('.ic-ai-metabox[data-source="1"]').each(function () {
			var $box = $(this);
			var config = sourceConfig();

			if (config && config.view) {
				renderSourceView($box, config.view);
			}
		});

		$(document).on('click', '.ic-ai-metabox[data-source="1"] [data-action]', function (event) {
			var $box = $(this).closest('.ic-ai-metabox');
			var action = String($(this).attr('data-action') || '');
			var view = $box.data('icAiSourceView');
			var $target;

			if (!sourceBox($box) || !view) {
				return;
			}
			event.preventDefault();
			if ('choose' === action) {
				openSourceMedia($box);
			} else if ('remove' === action) {
				sourcePost($box, 'ic_ai_source_document_remove');
			} else if ('privacy' === action) {
				// The open state lives on the box, so it survives re-renders on this page and is closed on page load.
				$box.data('icAiSourcePrivacyOpen', !$box.data('icAiSourcePrivacyOpen'));
				$target = $(document.getElementById(String($(this).attr('aria-controls') || '')));
				$target.prop('hidden', !$box.data('icAiSourcePrivacyOpen'));
				$(this).attr('aria-expanded', $box.data('icAiSourcePrivacyOpen') ? 'true' : 'false').text(view.card && view.card.privacy ? String($box.data('icAiSourcePrivacyOpen') ? view.card.privacy.hide || '' : view.card.privacy.label || '') : '');
			} else if ('readAgain' === action) {
				renderSourceView($box, view, { readAgain: true });
				$box.find('.ic-ai-source-main').trigger('focus');
			} else if ('cancel' === action) {
				renderSourceView($box, view);
				$box.find('.ic-ai-source-main').trigger('focus');
			} else if ('chooseValue' === action) {
				$target = $box.find('[data-ic-ai-choice]').first();
				if ($target.length) {
					if ($target[0].scrollIntoView) {
						$target[0].scrollIntoView({ block: 'center' });
					}
					$target.find('input[type="radio"]').first().trigger('focus');
				}
			} else if ('goField' === action) {
				$target = $(String($(this).attr('data-selector') || '')).first();
				if ($target.length) {
					$target.trigger('focus');
					if ($target[0].scrollIntoView) {
						$target[0].scrollIntoView({ block: 'center' });
					}
				}
			} else if ('without' === action || 'withoutPdf' === action) {
				startSourceEnhance($box, 'skip');
			} else if ('useAnyway' === action) {
				sourceOverride($box, 'use', '');
			} else if ('usePick' === action) {
				sourceOverride($box, 'use', String($box.find('.ic-ai-source-decision input[name="ic-ai-source-pick"]:checked').val() || ''));
			} else if ('undo' === action) {
				sourceOverride($box, 'undo', '');
			} else if ('check' === action) {
				startSourceCheck($box);
			} else if ('checkDiff' === action && view.check && view.check.diff) {
				// E3: opens C from the stored facts, without a request.
				$box.data('icAiSourceCheckPanel', view.check.diff);
				renderSourceView($box, view);
			} else if ('checkApply' === action) {
				applySourceCheck($box);
			} else if ('checkAnyway' === action) {
				sourceOverride($box, 'use', '', 'check');
			} else if ('checkPick' === action) {
				sourceOverride($box, 'use', String($box.find('.ic-ai-source-decision input[name="ic-ai-source-pick"]:checked').val() || ''), 'check');
			}
		});

		$(document).on('change', '.ic-ai-source-dec input[name="ic-ai-source-pick"]', function () {
			sourcePickChanged($(this));
		});

		$(document).on('change', '.ic-ai-metabox[data-source="1"] .ic-ai-check-card input', function () {
			sourceCheckToggled($(this));
		});
	}

	function submitPreviewRequest($box, formData, jobId) {
		var $button = $box.find('.ic-ai-preview-button');
		var $results = $box.find('.ic-ai-preview-results');
		var docs = sourceBox($box);
		var sourceParams = docs ? ($box.data('icAiSourceParams') || {}) : {};
		var reading = docs && sourceParams.source_mode !== 'skip' && $box.data('icAiSourceView') && $box.data('icAiSourceView').costs && Number(sourceParams.source_expected_credits || 0) > Number($box.data('icAiSourceView').costs.enhance || 1);
		var closesCheck = docs && !!$box.data('icAiSourceCheckPanel');
		var requestData = {
			action: 'ic_ai_preview_post',
			nonce: icAIAdmin.nonce,
			target_key: targetKey(),
			object_id: icAIAdmin.postId,
			form_data: formData
		};
		if ('classic' === icAIAdmin.editorType || 'block' === icAIAdmin.editorType) {
			requestData.editor_type = icAIAdmin.editorType;
		}

		$.extend(requestData, sourceParams);

		clearQueuedRetry($box, false);
		if (closesCheck) {
			// SOURCE-PHASE7B: Enhance closes an open check panel.
			$box.removeData('icAiSourceCheckPanel');
			if (!reading) {
				renderSourceView($box, $box.data('icAiSourceView'));
			}
		}
		$button.prop('disabled', true);
		if (reading) {
			$box.data('icAiSourceBusy', true);
			// D keeps the clicked button's label and cost (Read again: "Read PDF Again & Enhance").
			renderSourceView($box, $box.data('icAiSourceView'), { busy: true, readAgain: 'analyze_again' === sourceParams.source_intent });
			clearLoadingState($results);
			$results.empty();
		} else {
			startLoadingState($results);
		}
		if (jobId) {
			requestData.job_id = jobId;
		}

		$.post(icAIAdmin.ajaxUrl, requestData).done(function (response) {
			var payload = response && response.success && response.data ? response.data : null;

			clearLoadingState($results);
			if (docs) {
				$box.removeData('icAiSourceBusy');
				renderSourceView($box, payload && payload.source ? payload.source : $box.data('icAiSourceView'));
			}

			if (!payload || typeof payload !== 'object') {
				$results.html('<p class="notice notice-error inline">' + escapeHtml(icAIAdmin.messages.error) + '</p>');
				return;
			}

			renderPreviewResults($results, payload);
		}).fail(function (xhr) {
			var message = icAIAdmin.messages.error;
			var data = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;
			var sourceView;

			clearLoadingState($results);

			if (data && data.queueable) {
				renderQueuedRetry($box, $results, data, formData);
				return;
			}

			if (docs) {
				$box.removeData('icAiSourceBusy');
				sourceView = data && data.source ? data.source : $box.data('icAiSourceView');
				if (data && data.source_error && sourceView) {
					sourceView = $.extend({}, sourceView, 'L' === data.source_error.state ? { notice: data.source_error } : { message: data.source_error });
				}
				renderSourceView($box, sourceView);
				if (data && data.source_error) {
					$results.empty();
					return;
				}
			}

			if (data && (data.license_flow || data.upgrade_url || data.buy_enhancements_url || data.plans)) {
				$results.html(renderRecoveryActions(data));
				return;
			}

			if (data && (data.code === 'ic_ai_field_too_large' || data.code === 'ic_ai_payload_too_large')) {
				$results.html('<p class="notice notice-error inline ic-ai-oversize-error">' + escapeHtml(data.message || icAIAdmin.messages.error) + '</p>');
				return;
			}

			if (data && data.message) {
				message = data.message;
			}

			$results.html('<p class="notice notice-error inline">' + escapeHtml(message) + '</p>');
		}).always(function () {
			clearLoadingState($results);
			if (!$box.data('icAiQueuedRetry')) {
				if (docs) {
					$box.removeData('icAiSourceBusy');
				}
				$button.prop('disabled', false);
			}
		});
	}

	function listScreen() {
		return icAIAdmin.listScreen && typeof icAIAdmin.listScreen === 'object' ? icAIAdmin.listScreen : null;
	}

	function syncListScreenVisibility(config) {
		var $columnToggle = $('#ic_ai_enhance-hide.hide-column-tog');
		var visible = $columnToggle.length ? $columnToggle.prop('checked') : config.columnVisible !== false;
		var action = String(config.bulkAction || '');
		var label = String(config.bulkActionLabel || '');

		$('.ic-ai-list-panel, .ic-ai-status-filter').prop('hidden', !visible);
		$('#bulk-action-selector-top, #bulk-action-selector-bottom').each(function () {
			var $selector = $(this);
			var $options = $selector.find('option').filter(function () {
				return String($(this).val()) === action;
			});

			if (!visible) {
				if (String($selector.val()) === action) {
					$selector.val('-1');
				}
				$options.remove();
				return;
			}

			if (!$options.length && action) {
				$('<option></option>').val(action).text(label).appendTo($selector);
			} else if ($options.length > 1) {
				$options.slice(1).remove();
			}
		});
	}

	// Keeps the review page's decision filter (Need your decision / Ready) on the next item.
	function reviewFilterUrl(url) {
		var match = /[?&]ic_ai_review_filter=(decision|ready)(?:&|$)/.exec(window.location.search);

		if (!match || !url || String(url).indexOf('ic_ai_review_filter=') !== -1) {
			return url;
		}

		return String(url) + (String(url).indexOf('?') === -1 ? '?' : '&') + 'ic_ai_review_filter=' + match[1];
	}

	function reviewScreen() {
		return icAIAdmin.reviewScreen && typeof icAIAdmin.reviewScreen === 'object' ? icAIAdmin.reviewScreen : null;
	}

	function listActionsContainer() {
		var $actions = $( '.ic-ai-list-actions' ).first();

		return $actions.length ? $actions : $( '.ic-ai-refine-actions' ).first();
	}

	function listPanelContainer() {
		return $('.ic-ai-list-panel').first();
	}

	function relocateListPanel() {
		var $panel = listPanelContainer();
		var $table = $('#posts-filter .wp-list-table').first();

		if (!$panel.length) {
			return;
		}
		if (!$table.length) {
			$table = $('form .wp-list-table').first();
		}
		if (!$table.length || $panel.next()[0] === $table[0]) {
			return;
		}

		$panel.insertBefore($table);
	}

	function selectedPostIds() {
		var ids = [];
		var config = listScreen();
		var selector = config && config.selectionSelector ? config.selectionSelector : 'post[]';

		$('tbody .check-column input[type="checkbox"][name="' + selector + '"]:checked').each(function () {
			var value = Number($(this).val());

			if (value > 0) {
				ids.push(value);
			}
		});

		return ids;
	}

	function buildPrimaryActionLabel(count, label, selectedMode) {
		count = Math.max(0, Number(count) || 0);
		label = String(label || '');

		if (selectedMode) {
			return icAIAdmin.messages.enhanceLabel + ' ' + count + ' ' + icAIAdmin.messages.selected + ' ' + label;
		}

		return icAIAdmin.messages.enhanceLabel + ' ' + count + ' ' + label;
	}

	// Returns the complete server-localized primary action label (registered
	// singular/plural item label, translated word order) for the current scope.
	function listActionLabel(config, selectedCount) {
		var labels = config && config.actionLabels && typeof config.actionLabels === 'object' ? config.actionLabels : {};

		if (selectedCount > 0) {
			if (Object.prototype.hasOwnProperty.call(labels, String(selectedCount))) {
				return String(labels[String(selectedCount)]);
			}

			return buildPrimaryActionLabel(selectedCount, config.scopeLabel, true);
		}

		return config.scopeActionLabel ? String(config.scopeActionLabel) : buildPrimaryActionLabel(config.scopeCount, config.scopeLabel, false);
	}

	// Returns the exact server-localized AI Credit usage label for the items the
	// primary list action would submit.
	function listUsageLabel(config, selectedCount) {
		var labels = config && config.usageLabels && typeof config.usageLabels === 'object' ? config.usageLabels : {};

		if (selectedCount > 0) {
			return Object.prototype.hasOwnProperty.call(labels, String(selectedCount)) ? String(labels[String(selectedCount)]) : '';
		}

		return config && config.scopeUsageLabel ? String(config.scopeUsageLabel) : '';
	}

	// Attached-PDF list estimate (bulk Enhance with PDFs). Every text comes
	// localized from the server; this script only fills in counts.
	function pdfFormat(template, args) {
		return String(template || '').replace(/%(\d)\$[sd]/g, function (match, index) {
			var value = args[Number(index) - 1];

			return value === undefined ? match : String(value);
		});
	}

	function pdfRowData(ids) {
		var rows = {};

		$('.ic-ai-list-cell[data-ic-ai-pdf]').each(function () {
			var $cell = $(this);
			var id = Number($cell.attr('data-post-id'));

			if (id > 0 && ids.indexOf(id) !== -1) {
				rows[id] = {
					bucket: String($cell.attr('data-ic-ai-pdf') || 'none'),
					cost: Number($cell.attr('data-ic-ai-pdf-cost') || 0),
					group: String($cell.attr('data-ic-ai-pdf-group') || '')
				};
			}
		});

		return rows;
	}

	function pdfEstimate(config, ids) {
		var pdf = config && config.pdf ? config.pdf : null;
		var enhance = pdf && pdf.costs ? Number(pdf.costs.enhance || 0) : 0;
		var estimate = { withPdf: 0, total: ids.length, lines: { saved: 0, read: 0, none: 0, unusable: 0 }, totalOn: 0, totalOff: ids.length * enhance };
		var override = pdf && pdf.selectionOverride && pdf.selectionOverride.key === ids.join(',') ? pdf.selectionOverride.estimate : null;
		var rows;
		var seen = {};

		if (!pdf) {
			return null;
		}
		if (!ids.length) {
			return pdf.scope;
		}
		if (override) {
			return override;
		}
		rows = pdfRowData(ids);
		ids.forEach(function (id) {
			var row = rows[id] || { bucket: 'none', cost: enhance, group: '' };
			var bucket = row.bucket;
			var cost = row.cost;

			// Same PDF and fields: the first product reads it, the others reuse it.
			if ('read' === bucket && row.group) {
				if (seen[row.group]) {
					bucket = 'saved';
					cost = enhance;
				}
				seen[row.group] = true;
			}
			if (!Object.prototype.hasOwnProperty.call(estimate.lines, bucket)) {
				bucket = 'none';
			}
			estimate.lines[bucket] += 1;
			estimate.totalOn += cost;
			if ('none' !== bucket) {
				estimate.withPdf += 1;
			}
		});

		return estimate;
	}

	// Server-built texts keyed by count (plural form per count); falls back to the last one.
	function pdfCountText(texts, count) {
		var keys;

		if (!texts || typeof texts !== 'object') {
			return String(texts || '');
		}
		if (Object.prototype.hasOwnProperty.call(texts, String(count))) {
			return String(texts[String(count)]);
		}
		keys = Object.keys(texts);

		return keys.length ? String(texts[keys[keys.length - 1]]) : '';
	}

	// The list's running task that uses attached PDFs (state E), else null.
	function pdfRunningTask(config) {
		var task = config && config.activeTask ? config.activeTask : null;

		return task && 'attached' === task.sourceMode && !isTaskTerminal(task) ? task : null;
	}

	function pdfBreakdownHtml(pdf, estimate) {
		var strings = pdf.strings || {};
		var items = [];

		['saved', 'read', 'none'].forEach(function (bucket) {
			var count = Number(estimate.lines[bucket] || 0);

			if (count > 0) {
				items.push(escapeHtml(pdfCountText(strings.lines[bucket], count)).replace('%1$s', '<b>' + count + '</b>'));
			}
		});
		if (Number(estimate.lines.unusable || 0) > 0) {
			var count = Number(estimate.lines.unusable);
			var key = String(count);
			var line = strings.unusable && strings.unusable[key] ? strings.unusable[key] : strings.unusable[Object.keys(strings.unusable || {}).pop()];
			var show = strings.show && strings.show[key] ? strings.show[key] : strings.show[Object.keys(strings.show || {}).pop()];

			items.push(escapeHtml(line).replace('%1$s', '<b>' + count + '</b>') + ' <a href="' + escapeHtml(String(pdf.unusableUrl || '')) + '">' + escapeHtml(show) + '</a>');
		}

		return '<ul><li>' + items.join('</li><li>') + '</li></ul><p class="ic-ai-pdf-hint">' + escapeHtml(strings.hint) + '</p>';
	}

	function pdfWarningHtml(pdf) {
		var strings = pdf.strings || {};
		var html = '<div class="ic-ai-source-msg ic-ai-source-msg-warning"><p class="ic-ai-source-msg-head"><span class="ic-ai-source-msg-icon" aria-hidden="true">!</span>' + escapeHtml(strings.lowHead) + '</p><p>' + escapeHtml(strings.lowBody) + '</p>';

		if (pdf.buyUrl) {
			html += '<p><a href="' + escapeHtml(String(pdf.buyUrl)) + '">' + escapeHtml(strings.buy) + '</a></p>';
		}

		return html + '</div>';
	}

	// Returns {use_pdf, expected_total} when the attached-PDF option is on, else null.
	function pdfStartFields(config, ids) {
		var $toggle = listActionsContainer().find('.ic-ai-pdf-toggle').first();
		var estimate;

		if (!config || !config.pdf || !$toggle.length || $toggle.hasClass('ic-ai-hidden') || !$toggle.find('.ic-ai-use-pdf').prop('checked')) {
			return null;
		}
		estimate = pdfEstimate(config, ids);

		return estimate && estimate.withPdf > 0 ? { use_pdf: 1, expected_total: Number(estimate.totalOn || 0) } : null;
	}

	function updatePdfControls(config, ids, $usage) {
		var pdf = config && config.pdf ? config.pdf : null;
		var $actions = listActionsContainer();
		var $panel = $actions.closest('.ic-ai-list-panel');
		var $toggle = $actions.find('.ic-ai-pdf-toggle').first();
		var $breakdown = $panel.find('.ic-ai-pdf-breakdown').first();
		var $warning = $panel.find('.ic-ai-pdf-warning').first();
		var running = pdfRunningTask(config);
		var estimate;
		var visible;
		var ticked;
		var shown;
		var label;

		if (!pdf || !$toggle.length) {
			return;
		}
		estimate = pdfEstimate(config, ids);
		visible = !!estimate && Number(estimate.withPdf) > 0;
		$toggle.toggleClass('ic-ai-hidden', !visible && !running);
		if (visible) {
			$toggle.find('.ic-ai-pdf-toggle-text').text(pdfFormat(pdf.strings.toggle, [estimate.withPdf, estimate.total]));
		}
		if (running) {
			// State E: ticked and locked, the run's confirmed total, no breakdown.
			$toggle.find('.ic-ai-use-pdf').prop('checked', true).prop('disabled', true);
			if ($usage.length) {
				label = running.confirmedUsageLabel ? String(running.confirmedUsageLabel) : '';
				$usage.html(creditUsageContentHtml(label));
				$usage.toggleClass('ic-ai-hidden', '' === label);
			}
			$breakdown.empty().prop('hidden', true);
			$warning.empty().prop('hidden', true);
			return;
		}
		ticked = visible && $toggle.find('.ic-ai-use-pdf').prop('checked');
		shown = ticked ? Number(estimate.totalOn || 0) : Number(visible ? estimate.totalOff : 0);
		if (ticked && $usage.length) {
			label = pdf.usageLabelsPdf && Object.prototype.hasOwnProperty.call(pdf.usageLabelsPdf, String(shown)) ? String(pdf.usageLabelsPdf[String(shown)]) : '';
			$usage.html(creditUsageContentHtml(label));
			$usage.toggleClass('ic-ai-hidden', '' === label);
		}
		if (ticked) {
			$breakdown.html(pdfBreakdownHtml(pdf, estimate)).prop('hidden', false);
		} else {
			$breakdown.empty().prop('hidden', true);
		}
		if (visible && pdf.remaining !== null && pdf.remaining !== undefined && Number(pdf.remaining) < shown) {
			$warning.html(pdfWarningHtml(pdf)).prop('hidden', false);
		} else {
			$warning.empty().prop('hidden', true);
		}
	}

	function updatePrimaryListButton() {
		var config = listScreen();
		var $actions = listActionsContainer();
		var $button = $actions.find('.ic-ai-list-start').first();
		var $usage = $actions.find('.ic-ai-credit-usage').first();
		var usageLabel;
		var ids;

		if (!config || !$button.length) {
			return;
		}

		ids = selectedPostIds();
		$button.text(listActionLabel(config, ids.length));
		if ($usage.length) {
			usageLabel = listUsageLabel(config, ids.length);
			$usage.html(creditUsageContentHtml(usageLabel));
			$usage.toggleClass('ic-ai-hidden', '' === usageLabel);
		}
		if (config.pdf) {
			updatePdfControls(config, ids, $usage);
		}
		if (config.check) {
			renderCheckLine(config, checkCounts(config, ids));
		}
	}

	function updateReviewLink(count, label) {
		var config = listScreen();
		var $link = listActionsContainer().find('.ic-ai-review-link').first();

		if (!config || !$link.length) {
			return;
		}

		count = Math.max(0, Number(count) || 0);
		config.reviewCount = count;
		// The server is the only producer of this label: it owns the formatted
		// count and the singular/plural form. Without a label the link keeps its
		// server-rendered text; this script never formats a number itself. The
		// count-driven disabled state below always runs.
		if (typeof label === 'string' && '' !== label) {
			$link.text(label);
		}
		var locked = !!(config.activeTask && config.activeTask.status && ['completed', 'failed', 'stopped'].indexOf(config.activeTask.status) === -1);
		$link.toggleClass('disabled', count < 1 || locked).attr('aria-disabled', locked ? 'true' : null).attr('tabindex', locked ? '-1' : null);
	}

	function singleReviewUrl(postId) {
		var config = listScreen();

		if (!config || !config.reviewUrl) {
			return '';
		}

		var parameter = 'taxonomy' === config.targetKind ? 'object_id' : 'post_id';
		return config.reviewUrl + (config.reviewUrl.indexOf('?') === -1 ? '?' : '&') + parameter + '=' + encodeURIComponent(postId);
	}

	function setListCellReviewLink($cell, postId) {
		var $action = $cell.find('.ic-ai-list-action').first();
		var $link = $('<a class="button button-secondary ic-ai-list-action" data-action="review"></a>')
			.attr('href', singleReviewUrl(postId) || '#')
			.text(icAIAdmin.messages.reviewDraftLabel);

		// Reviewing an existing suggestion uses no AI Credit.
		$cell.find('.ic-ai-credit-usage').remove();

		if ($action.length) {
			$action.replaceWith($link);
			return;
		}

		$cell.find('.ic-ai-list-cell-actions').first().append($link);
	}

	function listCellFeedback($cell) {
		var $feedback = $cell.find('.ic-ai-list-feedback').first();

		if (!$feedback.length) {
			$feedback = $('<div class="ic-ai-list-feedback" aria-live="polite"></div>').appendTo($cell);
		}

		return $feedback;
	}

	var taskWordState = null;

	function taskWords(task) {
		var words = Array.isArray(icAIAdmin.taskWords) && icAIAdmin.taskWords.length ? icAIAdmin.taskWords.slice() : [];
		var check = listScreen() && listScreen().check ? listScreen().check : null;

		// Bulk check: only "Reading PDFs".
		if (task && 'check' === task.operation && check && check.strings && check.strings.running) {
			return [String(check.strings.running)];
		}

		words.unshift( task && task.operation === 'refine' ? icAIAdmin.messages.refineTaskRunning : icAIAdmin.messages.taskRunning );

		return words;
	}

	function currentTaskWord() {
		if (taskWordState && taskWordState.words.length) {
			return taskWordState.words[taskWordState.wordIndex % taskWordState.words.length];
		}

		return icAIAdmin.messages.taskRunning;
	}

	function taskCountText(task) {
		var processed = Number(task && task.processed ? task.processed : 0);
		var total = Number(task && task.total ? task.total : 0);

		return processed + '/' + total;
	}
	function isTaskTerminal(task) {
		return !!task && (task.status === 'completed' || task.status === 'failed' || task.status === 'stopped');
	}

	function taskRunningMarkup(task) {
		var seconds = taskWordState ? taskWordState.seconds : 0;
		var wording = taskWaitsForWindowReset( task ) ? icAIAdmin.messages.windowWait : loadingWordMarkup( currentTaskWord() );

		return [
			'<span class="ic-ai-loading-state">',
			'<span class="ic-ai-loading-wording" aria-hidden="true">', taskWaitsForWindowReset( task ) ? escapeHtml( wording ) : wording, '</span>',
			'<span class="ic-ai-loading-elapsed" aria-hidden="true">',
			'<span class="ic-ai-loading-elapsed-value">', escapeHtml(formatElapsedTime(seconds)), '</span> ',
			'<span class="ic-ai-loading-count">', escapeHtml(taskCountText(task)), '</span>',
			'</span>',
			'</span>'
		].join('');
	}

	function taskWaitsForWindowReset( task ) {
		return !!task && 'window_rate' === task.noticeCode;
	}

	function clearTaskWordTimeout() {
		if ( taskWordState && taskWordState.timeoutId ) {
			window.clearTimeout( taskWordState.timeoutId );
			taskWordState.timeoutId = 0;
		}
	}

	function taskProgressMarkup(task) {
		var html = '';
		var actionLabel = task && task.lastErrorActionLabel ? String(task.lastErrorActionLabel) : icAIAdmin.messages.upgradePlan;
		var refine      = task && task.operation === 'refine';
		if (task && task.notice) {
			html += '<span class="ic-ai-task-notice">' + escapeHtml(String(task.notice)) + '</span>';
			if (task.noticeActionUrl) { html += ' <a class="button-link" href="' + escapeHtml(String(task.noticeActionUrl)) + '">' + escapeHtml(String(task.noticeActionLabel || icAIAdmin.messages.upgradePlan)) + '</a> ' + escapeHtml( icAIAdmin.messages.windowRateSuffix ); }
			html += ' ';
		}

		if (task && task.lastError) {
			html += escapeHtml(String(task.lastError));
			if (task.lastErrorActionUrl) {
				html += ' <a class="button-link" href="' + escapeHtml(String(task.lastErrorActionUrl)) + '">' + escapeHtml(actionLabel) + '</a>';
			}
			html += ' ';
		}

		if (task && task.status === 'completed') {
			html += escapeHtml( refine ? icAIAdmin.messages.refineTaskComplete : icAIAdmin.messages.taskComplete );
			return html;
		}
		if (task && task.status === 'failed') {
			html += escapeHtml( refine ? icAIAdmin.messages.refineTaskFailed : icAIAdmin.messages.taskFailed );
			if (task.terminalCode === 'ic_ai_quota_blocked' && Number(task.pending || 0) > 0) {
				html += ' <button type="button" class="button-link ic-ai-continue-accepted" data-task-id="' + escapeHtml(String(task.id || '')) + '">' + escapeHtml(icAIAdmin.messages.continueAccepted) + '</button>';
			}
			return html;
		}
		if (task && task.status === 'stopped') {
			return escapeHtml(icAIAdmin.messages.taskStopped) + (Number(task.pending || 0) > 0 ? ' <button type="button" class="button-link ic-ai-continue-accepted" data-task-id="' + escapeHtml(String(task.id || '')) + '">' + escapeHtml(icAIAdmin.messages.continueAccepted) + '</button>' : '');
		}
		if (task && task.status === 'stopping') {
			html += escapeHtml(icAIAdmin.messages.taskStopping);
			return html;
		}

		html += taskRunningMarkup(task);
		if (task && task.canStop) {
			html += ' <button type="button" class="button-link ic-ai-stop-task" data-task-id="' + escapeHtml(String(task.id || '')) + '">' + escapeHtml(icAIAdmin.messages.stopTask) + '</button>';
		}

		return html;
	}

	function taskProgressInPlaceReady($progress) {
		return taskWordState && taskWordState.built &&
			taskWordState.$wording && taskWordState.$wording.length &&
			taskWordState.$wording.closest('body').length &&
			taskWordState.$progress && taskWordState.$progress[0] === $progress[0];
	}

	function writeTaskProgress(task) {
		var $progress = task && 'check' === task.operation ? $('.ic-ai-check-progress').first() : listActionsContainer().find('.ic-ai-list-progress').first();
		var isRunning = !task || !isTaskTerminal(task);
		var hasError = !!(task && task.lastError);
		var $wording;
		var fingerprint = JSON.stringify({id: task && task.id || '', status: task && task.status || '', operation: task && task.operation || '', canStop: !!(task && task.canStop), notice: task && task.notice || '', noticeCode: task && task.noticeCode || '', noticeActionUrl: task && task.noticeActionUrl || '', noticeActionLabel: task && task.noticeActionLabel || '', lastError: task && task.lastError || '', terminalCode: task && task.terminalCode || '', pending: Number(task && task.pending || 0)});

		if (!$progress.length) {
			return;
		}

		// In-place path: steady running updates mutate text/inner content only,
		// so `.ic-ai-loading-wording` is never rebuilt and its palette animation keeps running.
		if (isRunning && !hasError && (!(task && task.notice) || taskWaitsForWindowReset( task )) && taskProgressInPlaceReady($progress) && taskWordState.structureFingerprint === fingerprint) {
			taskWordState.$elapsedValue.text(formatElapsedTime(taskWordState.seconds));
			taskWordState.$count.text(taskCountText(task));
			if (taskWordState.wordIndex !== taskWordState.lastWordIndex) {
				taskWordState.$wording.html(loadingWordMarkup(currentTaskWord()));
				taskWordState.lastWordIndex = taskWordState.wordIndex;
			}
			return;
		}

		// Full-build path: not running, error present, or the running structure isn't built yet.
		$progress.html(taskProgressMarkup(task));

		if (!isRunning) {
			if (taskWordState) {
				taskWordState.built = false;
			}
			return;
		}

		$wording = $progress.find('.ic-ai-loading-wording').first();
		$wording.css('animation-name', ensureLoadingPaletteAnimation());

		if (taskWordState) {
			taskWordState.$progress = $progress;
			taskWordState.$wording = $wording;
			taskWordState.$elapsedValue = $progress.find('.ic-ai-loading-elapsed-value').first();
			taskWordState.$count = $progress.find('.ic-ai-loading-count').first();
			taskWordState.lastWordIndex = taskWordState.wordIndex;
			taskWordState.built = true;
			taskWordState.structureFingerprint = fingerprint;
		}
	}

	function setTaskButtonsDisabled(disabled) {
		var $actions = listActionsContainer();

		$actions.find( '.ic-ai-list-start, .ic-ai-start-refine' ).toggleClass( 'disabled', ! ! disabled ).prop( 'disabled', ! ! disabled );
		$actions.find( '.ic-ai-use-pdf' ).prop( 'disabled', ! ! disabled );
		$( '.ic-ai-check-start' ).toggleClass( 'disabled', ! ! disabled ).prop( 'disabled', ! ! disabled );
		$( '.ic-ai-run-summary button' ).prop( 'disabled', ! ! disabled );
		$( '.ic-ai-edit-answers' ).toggleClass( 'ic-ai-hidden', ! ! disabled );
		$( '.ic-ai-review-card' ).each(
			function () {
				setReviewActionsDisabled( $( this ), disabled );
			}
		);
	}

	function renderTaskProgress() {
		if (!taskWordState || !taskWordState.lastTask) {
			return;
		}

		writeTaskProgress(taskWordState.lastTask);
	}

	function scheduleNextTaskWord() {
		if (!taskWordState || taskWaitsForWindowReset( taskWordState.lastTask ) || taskWordState.timeoutId) {
			return;
		}

		taskWordState.timeoutId = window.setTimeout(function () {
			if ( taskWordState ) {
				taskWordState.timeoutId = 0;
			}
			if (!taskWordState || !taskWordState.words.length) {
				return;
			}

			taskWordState.wordIndex = (taskWordState.wordIndex + 1) % taskWordState.words.length;
			renderTaskProgress();
			scheduleNextTaskWord();
		}, randomWordDelay());
	}

	function stopTaskWordRotation() {
		clearTaskWordTimeout();
		if (taskWordState && taskWordState.intervalId) {
			window.clearInterval(taskWordState.intervalId);
		}

		taskWordState = null;
	}

	function startTaskWordRotation(task) {
		stopTaskWordRotation();
		taskWordState = {
			words: shuffleLoadingWords( taskWords( task ) ),
			wordIndex: 0,
			lastWordIndex: 0,
			seconds: 0,
			timeoutId: 0,
			intervalId: 0,
			lastTask: task || null,
			built: false,
			structureFingerprint: '',
			$progress: null,
			$wording: null,
			$elapsedValue: null,
			$count: null
		};
		taskWordState.intervalId = window.setInterval(function () {
			if (!taskWordState) {
				return;
			}

			taskWordState.seconds += 1;
			renderTaskProgress();
		}, 1000);
		if ( ! taskWaitsForWindowReset( task ) ) {
			scheduleNextTaskWord();
		}
	}

	function syncTaskWordRotation( task ) {
		if ( ! taskWordState ) {
			return;
		}
		taskWordState.lastTask = task;
		if ( taskWaitsForWindowReset( task ) ) {
			clearTaskWordTimeout();
			return;
		}
		if ( ! taskWordState.timeoutId ) {
			scheduleNextTaskWord();
		}
	}

	function stopTaskPolling() {
		if (window.icAiTaskPollId) {
			window.clearTimeout(window.icAiTaskPollId);
			window.icAiTaskPollId = 0;
		}
		stopTaskWordRotation();
	}

	function handleTaskUpdate(task) {
		var $progress = listActionsContainer().find('.ic-ai-list-progress').first();
		var reloadDelayMs = Number(task && task.reloadDelayMs ? task.reloadDelayMs : 0);
		var shouldAutoReload = reloadDelayMs > 0;
		updateReviewControls(task);

		if (!$progress.length) {
			return;
		}

		if (taskWordState) {
			syncTaskWordRotation( task );
		}

		writeTaskProgress(task);
		var config = listScreen();
		var $checkLine = $('.ic-ai-check-line').first();
		if (task && 'check' === task.operation && $checkLine.length) {
			// A check run: the line shows the run's products and confirmed cost, without the detail.
			if (task.checkLabel) {
				$checkLine.find('.ic-ai-check-start').text(String(task.checkLabel));
			}
			if (task.checkUsage) {
				$checkLine.find('.ic-ai-check-usage').html(creditUsageContentHtml(task.checkUsage));
			}
			$checkLine.prop('hidden', false).find('.ic-ai-check-detail, .ic-ai-check-hint, .ic-ai-check-warning').prop('hidden', true);
		}
		if ( config && task && task.reviewCount !== undefined ) {
			config.reviewCount = Number( task.reviewCount ) || 0;
			config.activeTask = task;
			updateReviewLink( config.reviewCount, task.reviewLabel );
		}
		if (!task || !task.status) {
			return;
		}

		if (isTaskTerminal(task)) {
			stopTaskWordRotation();
			setTaskButtonsDisabled(false);
			writeRunSummary(task);
			if ('attached' === task.sourceMode && config && config.pdf) {
				listActionsContainer().find('.ic-ai-use-pdf').prop('checked', false);
				updatePrimaryListButton();
			}
			if ('check' === task.operation && task.checkSummaryHtml && $checkLine.length) {
				$checkLine.find('.ic-ai-check-summary').remove();
				$checkLine.append(String(task.checkSummaryHtml));
			}
			// A finished check reloads the list for every end, so its counts come from the server.
			if ((task.status === 'completed' || task.status === 'stopped' || 'check' === task.operation) && shouldAutoReload) {
				window.setTimeout(function () {
					window.location.reload();
				}, reloadDelayMs);
			}
			return;
		}

		setTaskButtonsDisabled(true);
		if (pdfRunningTask(config) && config.pdf) {
			updatePrimaryListButton();
		}
	}

	// Shows the finished-run summary of a run that used attached PDFs (server-rendered).
	function writeRunSummary(task) {
		var $panel = listActionsContainer().closest('.ic-ai-list-panel');
		var html = task && task.pdfSummaryHtml ? String(task.pdfSummaryHtml) : '';

		if (!html || !$panel.length) {
			return;
		}
		$panel.find('.ic-ai-run-summary').remove();
		$panel.append(html);
		$panel.find('.ic-ai-use-pdf').prop('checked', false);
		updatePrimaryListButton();
	}

	function updateReviewControls(task) {
		if (!task || !task.targetKey) {
			return;
		}
		var terminalUnlocked = ['completed', 'failed', 'stopped'].indexOf(String(task.status || '')) !== -1 && Number(task.pending || 0) === 0 && Number(task.reviewCount || 0) > 0;
		var targetKeyValue = String(task.targetKey).replace(/"/g, '\\"');
		$( '[data-target-key="' + targetKeyValue + '"]' ).filter('.ic-ai-review-link, .ic-ai-list-action[data-action="review"]').add( $( '[data-target-key="' + targetKeyValue + '"]' ).find('.ic-ai-review-link, .ic-ai-list-action[data-action="review"]') ).each(function () {
			var $control = $(this);
			$control.toggleClass('disabled', !terminalUnlocked);
			if (terminalUnlocked) {
				$control.removeAttr('disabled aria-disabled tabindex');
			} else {
				$control.attr('aria-disabled', 'true').attr('tabindex', '-1');
				if ($control.is('button')) {
					$control.attr('disabled', 'disabled');
				}
			}
		});
	}

	function pollTask(taskId) {
		if (!taskId) {
			return;
		}

		// Clear only the pending poll timeout; the word-rotation timer keeps running between polls.
		if (window.icAiTaskPollId) {
			window.clearTimeout(window.icAiTaskPollId);
			window.icAiTaskPollId = 0;
		}
		$.post(icAIAdmin.ajaxUrl, {
			action: 'ic_ai_list_task_status',
			nonce: icAIAdmin.nonce,
			task_id: taskId
		}).done(function (response) {
			if (!response || !response.success || !response.data || !response.data.task) {
				return;
			}

			handleTaskUpdate(response.data.task);
			if (!isTaskTerminal(response.data.task)) {
				window.icAiTaskPollId = window.setTimeout(function () {
					pollTask(taskId);
				}, 3000);
			}
		}).fail(function () {
			window.icAiTaskPollId = window.setTimeout(function () {
				pollTask(taskId);
			}, 5000);
		});
	}

	$(document).on('click', '.ic-ai-continue-accepted', function () {
		var taskId = String($(this).data('task-id') || '');
		if (taskId) {
			$.post(icAIAdmin.ajaxUrl, { action: 'ic_ai_resume_accepted_jobs', nonce: icAIAdmin.nonce, task_id: taskId }).done(function () { pollTask(taskId); });
		}
	});
	$(document).on('click', '.ic-ai-stop-task', function () {
		var taskId = String($(this).data('task-id') || '');
			if (!taskId || !window.confirm(icAIAdmin.messages.confirmStopTask)) { return; }
		$.post(icAIAdmin.ajaxUrl, { action: 'ic_ai_stop_list_task', nonce: icAIAdmin.nonce, task_id: taskId }).done(function (response) {
			if (response && response.success) { if (response.data && response.data.task) { handleTaskUpdate(response.data.task); } pollTask(taskId); }
		});
	});

	function collectSavedPreviewPayload($form) {
		var payload = {
			selected_fields: [],
			field_values: {}
		};

		var sourceFields = [];
		var sourceChoices = {};
		var hasChoice = false;

		$form.find('.ic-ai-preview-field').each(function () {
			var $field = $(this);
			var fieldKey = String($field.data('field-key') || '');
			var sourceKey = $field.attr('data-source-key');
			var picked;

			if ($field.is('[data-ic-ai-empty]')) {
				return;
			}
			// PDF rows post only their keys (and the chosen option index); the server takes the values from the suggestion.
			if (sourceKey) {
				if ($field.is('[data-ic-ai-choice]')) {
					picked = String($field.find('input[type="radio"]:checked').val() || '');
					if (/^[0-9]+$/.test(picked)) {
						sourceChoices[sourceKey] = picked;
						hasChoice = true;
					}
				} else if ($field.find('.ic-ai-apply-toggle').is(':checked')) {
					sourceFields.push(sourceKey);
				}
				return;
			}
			if (!fieldKey || !$field.find('.ic-ai-apply-toggle').is(':checked')) {
				return;
			}

			payload.selected_fields.push(fieldKey);
			payload.field_values[fieldKey] = savedPreviewFieldValue($field, fieldKey);
		});
		if (sourceFields.length) {
			payload.source_fields = sourceFields;
		}
		if (hasChoice) {
			payload.source_choices = sourceChoices;
		}

		return payload;
	}

	// Gathers the CURRENT values shown in the review draft form (saved draft plus any
	// in-progress edits the reviewer made before refining) keyed by field key, so the
	// refine bases its payload on exactly what the reviewer currently sees rather than
	// on the last-saved draft alone. Returns null when no review draft form is present.
	function collectReviewDraftFields($container) {
		var $form = $container.closest('.ic-ai-review-card, .ic-ai-metabox').find('.ic-ai-saved-preview-form').first();

		if (!$form.length) {
			return null;
		}

		var fields = {};
		var found = false;

		$form.find('.ic-ai-preview-field').each(function () {
			var $field = $(this);
			var fieldKey = String($field.data('field-key') || '');

			if (!fieldKey || !$field.find('.ic-ai-preview-value').length) {
				return;
			}

			fields[fieldKey] = savedPreviewFieldValue($field, fieldKey);
			found = true;
		});

		return found ? fields : null;
	}

	function savedPreviewFieldValue($field, fieldKey) {
		var config = icAIAdmin.fields && icAIAdmin.fields[fieldKey] ? icAIAdmin.fields[fieldKey] : null;
		var value = $field.find('.ic-ai-preview-value').val();

		if (!config || config.type !== 'group') {
			return normalizePostContentBlocks(config, value);
		}

		try {
			value = JSON.parse(value);
		} catch (error) {
			// Leave invalid JSON as text so the server can decide how to handle it.
		}

		return value;
	}

	function previewTextareaDisplayHtml(value) {
		return escapeHtml(value == null ? '' : String(value)).replace(/\n/g, '<br>');
	}

	function setSavedPreviewApplyState($form, applying) {
		var $button = $form.find('.ic-ai-apply-saved-preview').first();

		if (!$button.length) {
			return;
		}

		if (!$button.data('defaultLabel')) {
			$button.data('defaultLabel', $button.text());
		}

		$button.prop('disabled', !!applying);
		$button.text(applying ? icAIAdmin.messages.applyingSaved : $button.data('defaultLabel'));
	}

	function applySavedPreviewForm($form) {
		var payload = collectSavedPreviewPayload($form);
		var postId = Number($form.data('object-id') || $form.data('post-id') || 0);
		var postType = String($form.data('post-type') || icAIAdmin.postType || '');
		var $feedback = $form.find('.ic-ai-preview-feedback').first();
		var rechecked = false;
		var pdfRows = [];

		$form.find('.ic-ai-preview-field[data-source-key]').each(function () {
			var $field = $(this);
			var choice = $field.is('[data-ic-ai-choice]');

			pdfRows.push({
				key: String($field.attr('data-source-key') || ''),
				choice: choice,
				picked: choice ? /^[0-9]+$/.test(String($field.find('input[type="radio"]:checked').val() || '')) : $field.find('.ic-ai-apply-toggle').is(':checked')
			});
		});

		if (!payload.selected_fields.length && !payload.source_fields && !payload.source_choices) {
			$feedback.html('<p class="notice notice-error inline">' + escapeHtml(icAIAdmin.messages.noneSelected) + '</p>');
			return;
		}

		$feedback.empty();
		setSavedPreviewApplyState($form, true);
		$.post(icAIAdmin.ajaxUrl, $.extend({
			action: 'ic_ai_apply_saved_preview',
			nonce: icAIAdmin.nonce,
			target_key: targetKey($form.data('target-key')),
			object_id: postId
		}, payload)).done(function (response) {
			var data = response && response.success && response.data ? response.data : null;
			var review = reviewScreen();
			var skippedKeys;
			var feedback = { decisions: {} };
			var navigate = function () {
				if (data.next_url && review && !review.singleMode) { window.location = reviewFilterUrl(data.next_url); return; }
				if (review && review.listUrl && (review.singleMode || Number(data.review_count) === 0)) {
					window.location = review.listUrl;
					return;
				}

				window.location.reload();
			};

			if (!data) {
				$feedback.html('<p class="notice notice-error inline">' + escapeHtml(icAIAdmin.messages.error) + '</p>');
				return;
			}

			skippedKeys = Array.isArray(data.skipped_keys) ? data.skipped_keys.map(String) : [];
			$.each(pdfRows, function (_, row) {
				if (row.key) {
					feedback.decisions[row.key] = row.picked ? (-1 !== $.inArray(row.key, skippedKeys) ? 'skipped' : 'applied') : (row.choice ? 'kept' : 'rejected');
				}
			});
			feedback = $.extend({
				targetKey: targetKey($form.data('target-key')),
				objectId: postId,
				operation: 'enhance',
				surface: 'review'
			}, feedback);
			updateReviewLink(data.review_count, data.review_label);
			if (Array.isArray(data.skipped) && data.skipped.length) {
				// Apply re-check: some PDF values were skipped; the page stays so the message can be read.
				rechecked = true;
				$feedback.html('<div class="notice notice-warning inline ic-ai-source-recheck"><p>' + escapeHtml(data.message || '') + '</p></div>');
				sendSourceFeedback(feedback);
				return;
			}
			if (pdfRows.length) {
				// The feedback event goes first; navigation waits for it (at most 2000 ms).
				sendSourceFeedback(feedback, navigate);
				return;
			}
			navigate();
		}).fail(function (xhr) {
			var message = icAIAdmin.messages.error;
			var data = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;

			if (data && data.message) {
				message = data.message;
			}
			$feedback.html('<p class="notice notice-error inline">' + escapeHtml(message) + '</p>');
		}).always(function () {
			setSavedPreviewApplyState($form, false);
			if (rechecked) {
				// The suggestion is gone after an apply: a second click has nothing left to apply.
				$form.find('.ic-ai-apply-saved-preview').prop('disabled', true);
			}
		});
	}

	function generateListPreview($cell, jobId) {
		var postId = Number($cell.data('post-id') || 0);
		var $feedback = listCellFeedback($cell);
		var $button = $cell.find('.ic-ai-list-action').first();
		var requestData = {
			action: 'ic_ai_generate_list_preview',
			nonce: icAIAdmin.nonce,
			target_key: targetKey($cell.data('target-key')),
			object_id: postId
		};
		if ($cell.closest('.ic-ai-review-card').length) {
			requestData.review_regenerate = 1;
		}

		clearSinglePreviewRetry($cell);
		$button.prop('disabled', true);
		startLoadingState($feedback, { compact: true });
		if (jobId) {
			requestData.job_id = jobId;
		}

		$.post(icAIAdmin.ajaxUrl, requestData).done(function (response) {
			var data = response && response.success && response.data ? response.data : null;

			clearLoadingState($feedback);
			if (!data) {
				$feedback.html('<p class="notice notice-error inline">' + escapeHtml(icAIAdmin.messages.error) + '</p>');
				return;
			}

			setListCellReviewLink($cell, postId);
			updateReviewLink(data.review_count, data.review_label);
			$feedback.empty();
		}).fail(function (xhr) {
			var data = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;
			if (data && data.code === 'ic_ai_review_locked' && data.list_url) {
				window.location = data.list_url;
				return;
			}
			var message = icAIAdmin.messages.error;

			clearLoadingState($feedback);
			if (data && data.queueable && data.job_id) {
				renderSinglePreviewQueuedRetry($cell, $feedback, data, function (nextJobId) {
					generateListPreview($cell, nextJobId);
				});
				return;
			}
			if (data && data.queueable) {
				$feedback.html(renderQueueableFeedback(normalizeSingleItemQueueablePayload(data, message), message));
				return;
			}
			if (data && (data.license_flow || data.upgrade_url || data.buy_enhancements_url || data.plans)) {
				$feedback.html(renderRecoveryActions(data));
				return;
			}
			if (data && data.message) {
				message = data.message;
			}
			$feedback.html('<p class="notice notice-error inline">' + escapeHtml(message) + '</p>');
		}).always(function () {
			clearLoadingState($feedback);
			if (!$cell.data('icAiSinglePreviewRetry')) {
				$button.prop('disabled', false);
			}
		});
	}

	function renderListTaskStartError($progress, data) {
		var message = data && data.message ? String(data.message) : icAIAdmin.messages.taskFailed;
		var url;

		$progress.text(message);
		if (data && data.license_flow) {
			url = safeNavigationUrl(data.settings_url || icAIAdmin.settingsUrl);
			if (url) {
				$progress.append(' ', $('<a class="button-link ic-ai-open-settings"></a>').attr('href', url).text(icAIAdmin.messages.openSettings));
			}
		}
	}

	// extra: optional POST fields of a summary action (use_pdf, expected_total,
	// from_task); without it the attached-PDF option decides. $origin: the
	// summary button that started it.
	function startListTask(scope, ids, extra, $origin) {
		var config = listScreen();
		var $progress = listActionsContainer().find('.ic-ai-list-progress').first();
		var postData;
		var pdfFields;

		if (!config) {
			return;
		}

		postData = {
			action: 'ic_ai_start_list_task',
			nonce: icAIAdmin.nonce,
			target_key: targetKey(config.targetKey),
			scope: scope,
			post_ids: Array.isArray(ids) ? ids : [],
			query: config.queryString || window.location.search
		};
		pdfFields = extra && typeof extra === 'object' ? extra : pdfStartFields(config, Array.isArray(ids) && 'selected' === scope ? ids : []);
		if (pdfFields) {
			postData = $.extend(postData, pdfFields);
		}
		setTaskButtonsDisabled(true);
		startTaskWordRotation({ status: 'running', processed: 0, total: Number(config.scopeCount || 0) });
		renderTaskProgress();
		$.post(icAIAdmin.ajaxUrl, postData).done(function (response) {
			var task = response && response.success && response.data ? response.data.task : null;

			if (!task || !task.id) {
				stopTaskWordRotation();
				setTaskButtonsDisabled(false);
				$progress.text(icAIAdmin.messages.taskFailed);
				return;
			}

			listActionsContainer().closest('.ic-ai-list-panel').find('.ic-ai-run-summary').remove();
			handleTaskUpdate(task);
			pollTask(task.id);
		}).fail(function (xhr) {
			var data = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;

			stopTaskWordRotation();
			setTaskButtonsDisabled(false);
			if (data && 'ic_ai_credit_cost_changed' === data.code && data.pdf) {
				applyCostChanged(config, scope, ids, data.pdf, $origin);
			}
			renderListTaskStartError($progress, data);
		});
	}

	// The server's total is higher than the clicked one: show it, so the user clicks again.
	function applyCostChanged(config, scope, ids, estimate, $origin) {
		var total = Number(estimate.totalOn || 0);
		var label = estimate.usageLabel ? String(estimate.usageLabel) : '';

		if ($origin && $origin.length) {
			$origin.attr('data-credits', String(total));
			if (label) {
				$origin.next('.ic-ai-credit-usage').html(creditUsageContentHtml(label));
			}
			return;
		}
		if (!config.pdf) {
			return;
		}
		if (label) {
			config.pdf.usageLabelsPdf = config.pdf.usageLabelsPdf || {};
			config.pdf.usageLabelsPdf[String(total)] = label;
		}
		if ('selected' === scope && Array.isArray(ids) && ids.length) {
			config.pdf.selectionOverride = { key: ids.join(','), estimate: estimate };
		} else {
			config.pdf.scope = $.extend({}, config.pdf.scope, estimate);
		}
		updatePrimaryListButton();
	}

	function startRefineTask() {
		var config    = reviewScreen();
		var $progress = listActionsContainer().find( '.ic-ai-list-progress' ).first();

		if ( ! config ) {
			return;
		}

		setTaskButtonsDisabled( true );
		startTaskWordRotation(
			{
				status: 'running',
				operation: 'refine',
				processed: 0,
				total: Number( config.awaitingCount || 0 )
			}
		);
		renderTaskProgress();
		$.post(
			icAIAdmin.ajaxUrl,
			{
				action: 'ic_ai_start_refine_task',
				nonce: icAIAdmin.nonce,
				target_key: targetKey(config.targetKey),
				review_context: 1
			}
		).done(
			function ( response ) {
				var task = response && response.success && response.data ? response.data.task : null;

				if ( ! task || ! task.id ) {
					stopTaskWordRotation();
					setTaskButtonsDisabled( false );
					$progress.text( icAIAdmin.messages.refineTaskFailed );
					return;
				}

				handleTaskUpdate( task );
				pollTask( task.id );
			}
		).fail(
			function ( xhr ) {
				var data = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;

				stopTaskWordRotation();
				setTaskButtonsDisabled( false );
				$progress.text( data && data.message ? data.message : icAIAdmin.messages.refineTaskFailed );
			}
		);
	}

	function bindListInteractions() {
		var config = listScreen();
		var activeTask = config && config.activeTask ? config.activeTask : null;

		if (!config) {
			return;
		}

		syncListScreenVisibility(config);
		updatePrimaryListButton();
		if (activeTask && activeTask.id && !isTaskTerminal(activeTask)) {
			startTaskWordRotation(activeTask);
			handleTaskUpdate(activeTask);
			pollTask(activeTask.id);
		}

		$(document).on('change', 'tbody .check-column input[type="checkbox"], #cb-select-all-1, #cb-select-all-2', function () {
			window.setTimeout(updatePrimaryListButton, 0);
		});
		$(document).on('change', '#ic_ai_enhance-hide.hide-column-tog', function () {
			syncListScreenVisibility(config);
		});

		$(document).on('click', '.ic-ai-list-start', function (event) {
			var ids = selectedPostIds();

			event.preventDefault();
			if ($(this).hasClass('disabled')) {
				return;
			}
			startListTask(ids.length ? 'selected' : 'query', ids);
		});

		$(document).on('change', '.ic-ai-use-pdf', function () {
			updatePrimaryListButton();
		});
		$(document).on('click', '.ic-ai-check-start', function (event) {
			var ids = selectedPostIds();
			var counts = checkCounts(listScreen(), ids);
			var fields;

			event.preventDefault();
			if ($(this).prop('disabled') || $(this).hasClass('disabled')) {
				return;
			}
			if (counts.toReadIn < 1) {
				startBulkCheck($(this));
				return;
			}
			// The click is the permission to send the PDFs that aren't read yet.
			fields = ids.length ? { mode: 'ids', ids: ids.join(',') } : { mode: 'query', query: config.queryString ? String(config.queryString) : '' };
			fields.expected_total = counts.cost;
			startCheckRun(fields, null);
		});
		$(document).on('click', '.ic-ai-check-only', function (event) {
			event.preventDefault();
			startBulkCheck($('.ic-ai-check-line .ic-ai-check-start').first());
		});
		$(document).on('click', '.ic-ai-check-retry, .ic-ai-check-read-waiting', function (event) {
			var $button = $(this);

			event.preventDefault();
			if ($button.prop('disabled') || !String($button.attr('data-ids') || '')) {
				return;
			}
			startCheckRun({ mode: 'ids', ids: String($button.attr('data-ids') || ''), expected_total: Number($button.attr('data-credits') || 0), from_task: String($button.attr('data-from-task') || '') }, $button);
		});
		$(document).on('click', '.ic-ai-summary-retry, .ic-ai-summary-with-pdf, .ic-ai-summary-without-pdf', function (event) {
			var $button = $(this);
			var ids = String($button.attr('data-ids') || '').split(',').map(Number).filter(function (id) {
				return id > 0;
			});
			var extra = { from_task: String($button.attr('data-from-task') || '') };

			event.preventDefault();
			if ($button.prop('disabled') || !ids.length) {
				return;
			}
			if (!$button.hasClass('ic-ai-summary-without-pdf')) {
				extra.use_pdf = 1;
				extra.expected_total = Number($button.attr('data-credits') || 0);
			}
			startListTask('selected', ids, extra, $button);
		});
		$(document).on('click', '.ic-ai-summary-dismiss', function (event) {
			var $summary = $(this).closest('.ic-ai-run-summary');

			event.preventDefault();
			$.post(icAIAdmin.ajaxUrl, {
				action: 'ic_ai_dismiss_list_summary',
				nonce: icAIAdmin.nonce,
				target_key: targetKey(config.targetKey)
			}).done(function (response) {
				if (response && response.success) {
					$summary.remove();
					if ($summary.hasClass('ic-ai-check-summary')) {
						renderCheckLine(config, checkCounts(config, selectedPostIds()));
					}
				}
			});
		});

		$(document).on('click', '.ic-ai-review-link.disabled', function (event) {
			event.preventDefault();
		});
		$(document).on('keydown', '.ic-ai-review-link.disabled, .ic-ai-list-action.disabled', function (event) {
			if (event.key === 'Enter' || event.key === ' ') {
				event.preventDefault();
			}
		});

		$(document).on('click', '.ic-ai-list-action', function () {
			if ($(this).hasClass('disabled') || $(this).attr('aria-disabled') === 'true') {
				return;
			}
			var $cell = $(this).closest('.ic-ai-list-cell');
			var action = String($(this).attr('data-action') || 'preview');

			if (action === 'review') {
				var reviewUrl = $(this).attr('data-review-url');
				if (reviewUrl) {
					window.location.href = reviewUrl;
				}
				return;
			}

			generateListPreview($cell);
		});

		$(document).on('click', '#doaction, #doaction2', function (event) {
			var $button = $(this);
			var selectorId = $button.attr('id') === 'doaction2' ? '#bulk-action-selector-bottom' : '#bulk-action-selector-top';
			var action = $(selectorId).val();
			var ids;

			if (action !== config.bulkAction) {
				return;
			}

			event.preventDefault();
			ids = selectedPostIds();
			if (!ids.length) {
				window.alert(icAIAdmin.messages.noneSelected);
				return;
			}
			startListTask('selected', ids);
		});
	}

	function reviewCardFeedback($card) {
		var $feedback = $card.find('.ic-ai-preview-feedback').first();

		if (!$feedback.length) {
			$feedback = $('<div class="ic-ai-preview-feedback" aria-live="polite"></div>').appendTo($card);
		}

		return $feedback;
	}

	function setReviewActionsDisabled($card, disabled) {
		$card.find( '.ic-ai-run-again, .ic-ai-skip-review, .ic-ai-apply-saved-preview, .ic-ai-field-edit, .ic-ai-field-done, .ic-ai-apply-toggle, .ic-ai-question-box :input' ).prop( 'disabled', ! ! disabled );
		$card.find('.ic-ai-cancel-review').toggleClass('disabled', !!disabled);
	}

	function regenerateReviewDraft($card, jobId) {
		var postId = Number($card.data('object-id') || $card.data('post-id') || 0);
		var $feedback = reviewCardFeedback($card);
		var requestData = {
			action: 'ic_ai_generate_list_preview',
			nonce: icAIAdmin.nonce,
			target_key: targetKey($card.data('target-key')),
			object_id: postId
			,review_context: 1
		};
		requestData.review_regenerate = 1;
		requestData.review_context = 1;
		// Enhance Again with a reusable PDF sends the saved facts (1 credit).
		if (!jobId && sourceConfig() && sourceConfig().view && sourceConfig().view.regenerate && $card.find('.ic-ai-source-review').length) {
			requestData.source_intent = 'enhance';
			requestData.source_expected_credits = Number(sourceConfig().view.regenerate.expected) || 0;
		}

		if (!postId) {
			return;
		}

		clearSinglePreviewRetry($card);
		setReviewActionsDisabled($card, true);
		startLoadingState($feedback);
		if (jobId) {
			requestData.job_id = jobId;
		}

		$.post(icAIAdmin.ajaxUrl, requestData).done(function (response) {
			if (response && response.success) {
				window.location.reload();
				return;
			}

			clearLoadingState($feedback);
			setReviewActionsDisabled($card, false);
			$feedback.html('<p class="notice notice-error inline">' + escapeHtml(icAIAdmin.messages.error) + '</p>');
		}).fail(function (xhr) {
			var data = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;
			var message = icAIAdmin.messages.error;
			if (data && data.code === 'ic_ai_review_locked' && data.list_url) {
				window.location = data.list_url;
				return;
			}
			if (data && data.code === 'ic_ai_review_locked' && data.list_url) {
				window.location = data.list_url;
				return;
			}

			clearLoadingState($feedback);
			if (data && data.queueable && data.job_id) {
				renderSinglePreviewQueuedRetry($card, $feedback, data, function (nextJobId) {
					regenerateReviewDraft($card, nextJobId);
				});
				return;
			}
			if (data && data.queueable) {
				setReviewActionsDisabled($card, false);
				$feedback.html(renderQueueableFeedback(normalizeSingleItemQueueablePayload(data, message), message));
				return;
			}
			if (data && (data.license_flow || data.upgrade_url || data.buy_enhancements_url || data.plans)) {
				setReviewActionsDisabled($card, false);
				$feedback.html(renderRecoveryActions(data));
				return;
			}
			if (data && data.message) {
				message = data.message;
			}
			setReviewActionsDisabled($card, false);
			$feedback.html('<p class="notice notice-error inline">' + escapeHtml(message) + '</p>');
		}).always(function () {
			clearLoadingState($feedback);
			if (!$card.data('icAiSinglePreviewRetry')) {
				setReviewActionsDisabled($card, false);
			}
		});
	}

	function skipReviewPost($card) {
		var postId = Number($card.data('object-id') || $card.data('post-id') || 0);
		var $feedback = reviewCardFeedback($card);

		if (!postId) {
			return;
		}

		setReviewActionsDisabled($card, true);
		$.post(icAIAdmin.ajaxUrl, {
			action: 'ic_ai_skip_review_post',
			nonce: icAIAdmin.nonce,
			target_key: targetKey($card.data('target-key')),
			object_id: postId
		}).done(function (response) {
			var data = response && response.success && response.data ? response.data : null;
			var review = reviewScreen();
			if (review && review.singleMode && review.listUrl) { window.location = review.listUrl; return; }
			if (data && data.next_url) { window.location = reviewFilterUrl(data.next_url); return; }
			window.location.reload();
		}).fail(function (xhr) {
			var data = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;
			var message = data && data.message ? data.message : icAIAdmin.messages.error;
			if (data && data.code === 'ic_ai_review_locked' && data.list_url) {
				window.location = data.list_url;
				return;
			}

			setReviewActionsDisabled($card, false);
			$feedback.html('<p class="notice notice-error inline">' + escapeHtml(message) + '</p>');
		});
	}

	// Review page "Product datasheet" panel: card without links, message, decision (R1, R2).
	function renderSourceReviewPanel($panel, view) {
		var review = view && view.review ? view.review : null;
		var html;

		if (!view || !view.card) {
			$panel.empty();
			return;
		}
		$panel.data('icAiSourceView', view);
		html = '<div class="ic-ai-source-review-panel">';
		if (review && review.title) {
			html += '<p class="ic-ai-source-review-title">' + escapeHtml(review.title) + '</p>';
		}
		html += sourceCardHtml($.extend({}, view, { card: $.extend({}, view.card, { links: [], hint: null, privacy: null }) }), false, false, false);
		if (review && Array.isArray(review.table) && review.table.length) {
			html += sourceIdTableHtml(review.head || ['', '', ''], review.table);
		}
		if (review && review.line) {
			html += '<p class="ic-ai-source-ro">' + escapeHtml(review.line) + '</p>';
		}
		if (view.message) {
			html += sourceMessageHtml(view.message, view);
		}
		if (view.decision) {
			html += sourceDecisionHtml(view.decision);
			$panel.closest('.ic-ai-review-card').find('.ic-ai-apply-saved-preview').removeClass('button-primary');
		}
		$panel.html(html + '</div>');
		if (view.decision) {
			$panel.find('.ic-ai-source-dec .button').first().addClass('button-primary');
		}
	}

	function sourceReviewPost($panel, data) {
		$panel.find(':button').prop('disabled', true);

		return $.post(icAIAdmin.ajaxUrl, $.extend({
			nonce: icAIAdmin.nonce,
			target_key: targetKey($panel.data('target-key')),
			object_id: Number($panel.data('object-id') || 0)
		}, data)).done(function (response) {
			if (response && response.success) {
				window.location.reload();
				return;
			}
			$panel.find(':button').prop('disabled', false);
			$panel.append('<p class="notice notice-error inline">' + escapeHtml(icAIAdmin.messages.error) + '</p>');
		}).fail(function () {
			$panel.find(':button').prop('disabled', false);
			$panel.append('<p class="notice notice-error inline">' + escapeHtml(icAIAdmin.messages.error) + '</p>');
		});
	}

	// SOURCE-PHASE7B R: the review page tabs (Suggestions | Check against the PDF), switched without a reload.
	function selectReviewTab($tab) {
		var $tabs = $tab.closest('.ic-ai-review-tabs');
		var $card = $tabs.closest('.ic-ai-review-card');
		var tab = String($tab.attr('data-tab') || '');

		$tabs.find('.ic-ai-review-tab').each(function () {
			var on = String($(this).attr('data-tab') || '') === tab;

			$(this).toggleClass('is-on', on).attr('aria-selected', on ? 'true' : 'false');
			if (on) {
				$(this).removeAttr('tabindex');
			} else {
				$(this).attr('tabindex', '-1');
			}
		});
		$card.children('.ic-ai-review-panel').each(function () {
			$(this).prop('hidden', String($(this).attr('data-tab') || '') !== tab);
		});
	}

	// R apply: only ticked rows and picked values; each sent key carries the sha256 of the value the row showed.
	function reviewCheckData($panel) {
		var $card = $panel.closest('.ic-ai-review-card');
		var data = {
			action: 'ic_ai_source_check_apply',
			nonce: icAIAdmin.nonce,
			target_key: targetKey($card.data('target-key')),
			object_id: Number($card.data('post-id') || 0),
			context: 'review',
			basis: String($panel.attr('data-basis') || ''),
			replace: [],
			fill: [],
			choice: {},
			shown: {}
		};

		$panel.find('tr.ic-ai-check-row').each(function () {
			var $row = $(this);
			var key = String($row.attr('data-key') || '');
			var type = String($row.attr('data-type') || '');
			var picked;

			if (!key || 'manual' === type) {
				return;
			}
			if ('several' === type) {
				picked = String($row.find('input[type="radio"]:checked').val() || '');
				if (!/^[0-9]+$/.test(picked)) {
					return;
				}
				data.choice[key] = picked;
			} else if ($row.find('input.ic-ai-check-toggle').is(':checked')) {
				data[('replace' === type ? 'replace' : 'fill')].push(key);
			} else {
				return;
			}
			data.shown[key] = String($row.attr('data-shown') || '');
		});

		return data;
	}

	function reviewCheckFeedback($panel, payload) {
		var html = payload && payload.message ? sourceMessageHtml(payload.message, null) : '';

		$.each(payload && Array.isArray(payload.notes) ? payload.notes : [], function (_, note) {
			html += '<p class="ic-ai-check-skip">' + escapeHtml(note) + '</p>';
		});
		$panel.find('.ic-ai-check-feedback').first().html(html);
	}

	function reviewCheckReplace($panel, html) {
		var $next = html ? $($.parseHTML(String(html))).filter('.ic-ai-check-review').first() : $();
		var label;
		var $tab;

		if (!$next.length) {
			return $panel;
		}
		$panel.replaceWith($next);
		// The tab pill follows the re-rendered panel ("N different", none when nothing differs).
		label = String($next.attr('data-count-label') || '');
		$tab = $next.closest('.ic-ai-review-card').find('.ic-ai-review-tab[data-tab="check"]');
		$tab.find('.ic-ai-review-tab-count').remove();
		if (label) {
			$tab.append('<span class="ic-ai-review-tab-count">' + escapeHtml(label) + '</span>');
		}

		return $next;
	}

	// The PDF facts shown in the R table and whether each was ticked or picked.
	function reviewCheckRows($panel) {
		var rows = [];

		$panel.find('tr.ic-ai-check-row').each(function () {
			var $row = $(this);
			var key = String($row.attr('data-key') || '');
			var type = String($row.attr('data-type') || '');

			if (!key || 'manual' === type) {
				return;
			}
			rows.push({
				key: key,
				type: type,
				picked: 'several' === type ? /^[0-9]+$/.test(String($row.find('input[type="radio"]:checked').val() || '')) : $row.find('input.ic-ai-check-toggle').is(':checked')
			});
		});

		return rows;
	}

	function applyReviewCheck($panel) {
		var data = reviewCheckData($panel);
		var rows = reviewCheckRows($panel);
		var error = function ($where, message) {
			$where.find('.ic-ai-check-feedback').first().html('<p class="notice notice-error inline ic-ai-check-error">' + escapeHtml(message || icAIAdmin.messages.error) + '</p>');
		};

		$panel.find('.ic-ai-check-error').remove();
		$panel.find('.ic-ai-check-apply').prop('disabled', true);

		return $.post(icAIAdmin.ajaxUrl, data).done(function (response) {
			var payload = response && response.success && response.data ? response.data : null;
			var $next;

			if (!payload) {
				$panel.find('.ic-ai-check-apply').prop('disabled', false);
				error($panel, response && response.data && response.data.message ? response.data.message : '');
				return;
			}
			$next = reviewCheckReplace($panel, payload.html);
			$next.find('.ic-ai-check-apply').prop('disabled', false);
			reviewCheckFeedback($next, payload);
			sendSourceFeedback($.extend({
				targetKey: data.target_key,
				objectId: data.object_id,
				operation: 'classify',
				surface: 'review'
			}, sourceCheckDecisions(rows, null, Array.isArray(payload.skipped_keys) ? payload.skipped_keys.map(String) : [])));
		}).fail(function (xhr) {
			var body = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;
			var $next = reviewCheckReplace($panel, body && body.html ? body.html : '');

			$next.find('.ic-ai-check-apply').prop('disabled', false);
			error($next, body && body.message ? body.message : '');
		});
	}

	function bindReviewCheckInteractions() {
		$(document).on('click', '.ic-ai-review-card .ic-ai-review-tab', function (event) {
			event.preventDefault();
			selectReviewTab($(this));
		});
		$(document).on('keydown', '.ic-ai-review-card .ic-ai-review-tab', function (event) {
			var $tabs = $(this).closest('.ic-ai-review-tabs').find('.ic-ai-review-tab');
			var index = $tabs.index(this);
			var next = -1;

			if ('ArrowRight' === event.key || 'ArrowLeft' === event.key) {
				next = (index + ('ArrowRight' === event.key ? 1 : $tabs.length - 1)) % $tabs.length;
			}
			if (next < 0) {
				return;
			}
			event.preventDefault();
			selectReviewTab($tabs.eq(next));
			$tabs.eq(next).trigger('focus');
		});
		$(document).on('click', '.ic-ai-check-review .ic-ai-check-apply', function (event) {
			event.preventDefault();
			applyReviewCheck($(this).closest('.ic-ai-check-review'));
		});
	}

	function bindSourceReviewInteractions() {
		var config = sourceConfig();
		var view = config && config.view ? config.view : null;

		if (!view || !$('.ic-ai-source-review').length) {
			return;
		}
		$('.ic-ai-source-review').each(function () {
			renderSourceReviewPanel($(this), view);
		});
		if (view.regenerate && view.cost) {
			$('.ic-ai-review-card .ic-ai-review-actions .ic-ai-credit-usage').first().html(creditUsageContentHtml(view.cost));
		}
		$(document).on('click', '.ic-ai-source-review [data-action]', function (event) {
			var $panel = $(this).closest('.ic-ai-source-review');
			var action = String($(this).attr('data-action') || '');

			event.preventDefault();
			if ('choose' === action) {
				openSourceMedia($panel, function (attachmentId) {
					sourceReviewPost($panel, { action: 'ic_ai_source_document_attach', attachment_id: attachmentId });
				});
			} else if ('useAnyway' === action || 'undo' === action) {
				sourceReviewPost($panel, { action: 'ic_ai_source_identity_override', override_action: 'useAnyway' === action ? 'use' : 'undo', group_id: '', context: 'review' });
			} else if ('usePick' === action) {
				sourceReviewPost($panel, { action: 'ic_ai_source_identity_override', override_action: 'use', group_id: String($panel.find('input[name="ic-ai-source-pick"]:checked').val() || ''), context: 'review' });
			}
		});
	}

	function bindReviewInteractions() {
		var review     = reviewScreen();
		var activeTask = review && review.activeTask ? review.activeTask : null;

		if ( ! review ) {
			return;
		}

		if ( activeTask && activeTask.id && !isTaskTerminal(activeTask) ) {
			startTaskWordRotation( activeTask );
			handleTaskUpdate( activeTask );
			pollTask( activeTask.id );
		}

		$( document ).on(
			'click',
			'.ic-ai-start-refine',
			function ( event ) {
				event.preventDefault();
				if ( $( this ).hasClass( 'disabled' ) ) {
					return;
				}
				startRefineTask();
			}
		);

		$(document).on('click', '.ic-ai-apply-saved-preview', function () {
			applySavedPreviewForm($(this).closest('.ic-ai-saved-preview-form'));
		});

		$(document).on('click', '.ic-ai-run-again', function () {
			regenerateReviewDraft($(this).closest('.ic-ai-review-card'));
		});

		$(document).on('click', '.ic-ai-skip-review', function () {
			skipReviewPost($(this).closest('.ic-ai-review-card'));
		});

		$(document).on('click', '.ic-ai-saved-preview-form .ic-ai-field-edit', function (event) {
			var $field = $(this).closest('.ic-ai-preview-field');

			event.preventDefault();
			$field.find('.ic-ai-preview-display').addClass('ic-ai-hidden');
			$(this).addClass('ic-ai-hidden');
			$field.find('.ic-ai-field-done').removeClass('ic-ai-hidden');
			$field.find('.ic-ai-preview-value').removeClass('ic-ai-hidden').trigger('focus');
		});

		$(document).on('click', '.ic-ai-saved-preview-form .ic-ai-field-done', function (event) {
			var $field = $(this).closest('.ic-ai-preview-field');
			var $display = $field.find('.ic-ai-preview-display').first();
			var $textarea = $field.find('.ic-ai-preview-value').first();

			event.preventDefault();
			$textarea.addClass('ic-ai-hidden');
			$(this).addClass('ic-ai-hidden');
			$display.removeClass('ic-ai-hidden');
			$field.find('.ic-ai-field-edit').removeClass('ic-ai-hidden');
			$display.html(previewTextareaDisplayHtml($textarea.val()));
		});

		$(document).on('change', '.ic-ai-saved-preview-form .ic-ai-apply-toggle', function () {
			var $field = $(this).closest('.ic-ai-preview-field');
			var $form = $(this).closest('.ic-ai-saved-preview-form');
			var fieldKey = String($field.data('field-key') || '');

			if (!fieldKey || $field.attr('data-source-key')) {
				return;
			}

			$.post(icAIAdmin.ajaxUrl, {
				action: 'ic_ai_save_apply_field_preference',
				nonce: icAIAdmin.nonce,
				target_key: targetKey($form.data('target-key')),
				field_key: fieldKey,
				enabled: $(this).is(':checked') ? 1 : 0
			});
		});
	}

	// Bulk "Check against PDFs": the list panel's second line, planned like IC_AI_Bulk_Check::plan().
	function checkCounts(config, ids) {
		var counts = { read: 0, unusable: 0, toRead: 0, checked: 0, readIn: 0, toReadIn: 0, cost: 0, readings: 0, over: 0 };
		var check = config && config.check ? config.check : null;
		var rows = [];
		var seen = {};
		var limit;
		var reading;
		var key;

		if (!check) {
			return counts;
		}
		if (!ids.length) {
			Object.keys(counts).forEach(function (name) {
				counts[name] = Number(check[name] || 0);
			});
			return counts;
		}
		key = ids.slice().sort(function (a, b) {
			return a - b;
		}).join(',');
		if (check.selectionOverride && check.selectionOverride.key === key) {
			return $.extend(counts, check.selectionOverride.counts);
		}
		limit = Math.max(1, Number(check.limit || 1));
		reading = Number(check.costs && check.costs.reading ? check.costs.reading : 0);
		$('.ic-ai-list-cell[data-ic-ai-pdf]').each(function () {
			var $cell = $(this);
			var id = Number($cell.attr('data-post-id'));

			if (id > 0 && ids.indexOf(id) !== -1) {
				rows.push({ id: id, bucket: String($cell.attr('data-ic-ai-pdf') || 'none'), local: '1' === String($cell.attr('data-ic-ai-pdf-read') || ''), group: String($cell.attr('data-ic-ai-pdf-group') || '') });
			}
		});
		rows.sort(function (a, b) {
			return a.id - b.id;
		});
		rows.forEach(function (row) {
			var local = 'saved' === row.bucket && row.local;

			if ('unusable' === row.bucket) {
				counts.unusable += 1;
				return;
			}
			if ('saved' !== row.bucket && 'read' !== row.bucket) {
				return;
			}
			counts[local ? 'read' : 'toRead'] += 1;
			if (counts.checked >= limit) {
				counts.over += 1;
				return;
			}
			counts.checked += 1;
			if (local) {
				counts.readIn += 1;
				return;
			}
			counts.toReadIn += 1;
			// The same PDF with the same fields is read once; facts the service keeps are free.
			if ('read' === row.bucket && !(row.group && seen[row.group])) {
				counts.cost += reading;
				counts.readings += 1;
				seen[row.group] = true;
			}
		});

		return counts;
	}

	// A check run of this list that hasn't finished, else null.
	function checkRunningTask(config) {
		var task = config && config.activeTask ? config.activeTask : null;

		return task && 'check' === task.operation && !isTaskTerminal(task) ? task : null;
	}

	function checkBold(template, count) {
		return escapeHtml(String(template || '')).replace(/%(1\$)?s/, '<b>' + escapeHtml(String(count)) + '</b>');
	}

	function renderCheckLine(config, counts) {
		var check = config && config.check ? config.check : null;
		var $line = $('.ic-ai-check-line').first();
		var strings;
		var limit;
		var detail;
		var parts = [];
		var reading;
		var only;
		var toRead;

		if (!check || !$line.length || checkRunningTask(config) || $line.find('.ic-ai-check-summary').length) {
			return;
		}
		strings = check.strings || {};
		limit = Math.max(1, Number(check.limit || 1));
		reading = Number(check.costs && check.costs.reading ? check.costs.reading : 0);
		$line.prop('hidden', counts.checked < 1);
		if (counts.checked < 1) {
			return;
		}
		$line.find('.ic-ai-check-start').text(pdfCountText(check.labels && check.labels.count ? check.labels.count : {}, counts.checked));
		$line.find('.ic-ai-check-usage').html(creditUsageContentHtml(counts.toReadIn > 0 && counts.cost > 0 ? pdfCountText(check.labels && check.labels.usage ? check.labels.usage : {}, counts.cost) : strings.noCredit));
		if (counts.toReadIn < 1) {
			// A: everything is read already; the click opens the results page.
			detail = escapeHtml(strings.intro);
			if (counts.unusable > 0) {
				detail += ' ' + escapeHtml(pdfCountText(strings.unusable, counts.unusable)) + ' <a href="' + escapeHtml(safeNavigationUrl(check.unusableUrl)) + '">' + escapeHtml(pdfCountText(strings.show, counts.unusable)) + '</a>';
			}
			if (counts.over > 0) {
				detail += ' ' + escapeHtml(strings.over);
			}
			$line.find('.ic-ai-check-detail').html(detail).prop('hidden', false);
			$line.find('.ic-ai-check-hint, .ic-ai-check-warning').empty().prop('hidden', true);
			return;
		}
		// B: some PDFs are read first.
		if (counts.readIn > 0) {
			parts.push(checkBold(strings.readLine, counts.readIn));
		}
		if (counts.cost < 1) {
			toRead = checkBold(strings.toReadFree, counts.toReadIn);
		} else if (counts.toReadIn * reading === counts.cost) {
			toRead = checkBold(pdfCountText(strings.toRead, counts.toReadIn), counts.toReadIn);
		} else {
			toRead = checkBold(String(strings.toReadTotal || '').replace('%2$s', pdfCountText(strings.credits, counts.cost)), counts.toReadIn);
		}
		parts.push(toRead);
		if (counts.unusable > 0) {
			parts.push(escapeHtml(pdfCountText(strings.unusable, counts.unusable)) + ' <a href="' + escapeHtml(safeNavigationUrl(check.unusableUrl)) + '">' + escapeHtml(pdfCountText(strings.show, counts.unusable)) + '</a>');
		}
		detail = parts.join(escapeHtml(strings.sep || ' · '));
		if (counts.over > 0) {
			detail += ' ' + escapeHtml(strings.over);
		}
		$line.find('.ic-ai-check-detail').html(detail).prop('hidden', false);
		only = Math.min(counts.read, limit);
		$line.find('.ic-ai-check-hint').html(escapeHtml(strings.hint) + (only > 0 ? ' <a href="#" class="ic-ai-check-only">' + escapeHtml(pdfCountText(check.labels && check.labels.only ? check.labels.only : {}, only)) + '</a>' : '')).prop('hidden', false);
		if (null !== check.remaining && undefined !== check.remaining && Number(check.remaining) < counts.cost) {
			$line.find('.ic-ai-check-warning').html(pdfWarningHtml(check)).prop('hidden', false);
		} else {
			$line.find('.ic-ai-check-warning').empty().prop('hidden', true);
		}
	}

	// Starts reading the PDFs that aren't read yet (state C); the results page follows from the summary (D).
	function startCheckRun(fields, $origin) {
		var config = listScreen();
		var $line = $('.ic-ai-check-line').first();
		var data = $.extend({
			action: 'ic_ai_bulk_check_start',
			nonce: icAIAdmin.nonce,
			target_key: targetKey($line.attr('data-target-key') || (config ? config.targetKey : ''))
		}, fields);

		$line.find('.ic-ai-check-error').remove();
		setTaskButtonsDisabled(true);
		$.post(icAIAdmin.ajaxUrl, data).done(function (response) {
			var task = response && response.success && response.data ? response.data.task : null;

			if (!task || !task.id) {
				setTaskButtonsDisabled(false);
				checkLineError($line, null);
				return;
			}
			if (config) {
				config.activeTask = task;
			}
			$('.ic-ai-run-summary').remove();
			startTaskWordRotation(task);
			handleTaskUpdate(task);
			pollTask(task.id);
		}).fail(function (xhr) {
			var body = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;

			setTaskButtonsDisabled(false);
			if (body && 'ic_ai_bulk_check_nothing_to_read' === body.code && !fields.from_task) {
				startBulkCheck($line.find('.ic-ai-check-start').first());
				return;
			}
			if (body && 'ic_ai_credit_cost_changed' === body.code && body.check && config && config.check) {
				applyCheckCostChanged(config, fields, body.check, $origin);
			}
			checkLineError($line, body);
		});
	}

	// The server's total is higher than the clicked one: show it, so the user clicks again.
	function applyCheckCostChanged(config, fields, counts, $origin) {
		var check = config.check;
		var cost = Number(counts.credits || counts.cost || 0);

		if ($origin && $origin.length) {
			$origin.attr('data-credits', String(cost));
			if (counts.usageLabel) {
				$origin.next('.ic-ai-credit-usage').html(creditUsageContentHtml(counts.usageLabel));
			}
			return;
		}
		check.labels = check.labels || {};
		check.labels.usage = check.labels.usage || {};
		if (counts.usageLabel) {
			check.labels.usage[String(cost)] = String(counts.usageLabel);
		}
		if ('ids' === fields.mode) {
			check.selectionOverride = { key: String(fields.ids).split(',').map(Number).sort(function (a, b) {
				return a - b;
			}).join(','), counts: counts };
		} else {
			Object.keys(counts).forEach(function (name) {
				if ('number' === typeof counts[name]) {
					check[name] = counts[name];
				}
			});
		}
		renderCheckLine(config, checkCounts(config, selectedPostIds()));
	}

	function checkLineError($line, body) {
		$line.append('<p class="notice notice-error inline ic-ai-check-error">' + escapeHtml(body && body.message ? body.message : icAIAdmin.messages.error) + '</p>');
	}

	function startBulkCheck($button) {
		var config = listScreen();
		var ids = selectedPostIds();
		var $line = $button.closest('.ic-ai-check-line');
		var data = {
			action: 'ic_ai_bulk_check_scope',
			nonce: icAIAdmin.nonce,
			target_key: targetKey($line.attr('data-target-key') || (config ? config.targetKey : ''))
		};

		if (ids.length) {
			data.mode = 'ids';
			data.ids = ids.join(',');
		} else {
			data.mode = 'query';
			data.query = config && config.queryString ? String(config.queryString) : '';
		}
		$line.find('.ic-ai-check-error').remove();
		$button.prop('disabled', true);
		$.post(icAIAdmin.ajaxUrl, data).done(function (response) {
			var url = response && response.success && response.data ? safeNavigationUrl(response.data.url) : '';

			if (url) {
				window.location.assign(url);
				return;
			}
			$button.prop('disabled', false);
			$line.append('<p class="notice notice-error inline ic-ai-check-error">' + escapeHtml(response && response.data && response.data.message ? response.data.message : icAIAdmin.messages.error) + '</p>');
		}).fail(function (xhr) {
			var body = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;

			$button.prop('disabled', false);
			$line.append('<p class="notice notice-error inline ic-ai-check-error">' + escapeHtml(body && body.message ? body.message : icAIAdmin.messages.error) + '</p>');
		});
	}

	// Bulk "Check against PDFs": the results page.
	function bulkCheckConfig() {
		return icAIAdmin.bulkCheck && typeof icAIAdmin.bulkCheck === 'object' ? icAIAdmin.bulkCheck : null;
	}

	// One product's picks in the shape of the review tab's apply request.
	function bulkCheckProduct($body) {
		var item = { id: Number($body.attr('data-post-id') || 0), basis: String($body.attr('data-basis') || ''), replace: [], fill: [], choice: {}, shown: {} };
		var rows = [];

		$body.find('tr.ic-ai-check-row').each(function () {
			var $row = $(this);
			var key = String($row.attr('data-key') || '');
			var type = String($row.attr('data-type') || '');
			var picked = false;
			var choice;

			if (!key || 'manual' === type || !$row.find('input').length) {
				return;
			}
			if ('several' === type) {
				choice = String($row.find('input[type="radio"]:checked').val() || '');
				picked = /^[0-9]+$/.test(choice);
				if (picked) {
					item.choice[key] = choice;
				}
			} else {
				picked = $row.find('input.ic-ai-check-toggle').is(':checked');
				if (picked) {
					item[('replace' === type ? 'replace' : 'fill')].push(key);
				}
			}
			if (picked) {
				item.shown[key] = String($row.attr('data-shown') || '');
			}
			rows.push({ key: key, type: type, picked: picked });
		});
		item.count = item.replace.length + item.fill.length + Object.keys(item.choice).length;

		return { item: item, rows: rows };
	}

	function bulkCheckState() {
		var products = [];
		var changes = 0;

		$('.ic-ai-bulk-check tbody.ic-ai-bulk-product').each(function () {
			var product = bulkCheckProduct($(this));

			if (product.item.count > 0) {
				changes += product.item.count;
				products.push(product);
			}
		});

		return { products: products, changes: changes };
	}

	function bulkCheckCountText(texts, count) {
		return Object.prototype.hasOwnProperty.call(texts || {}, String(count)) ? String(texts[String(count)]) : pdfCountText(texts, count).replace(/\d+/, String(count));
	}

	function updateBulkCheckApply() {
		var config = bulkCheckConfig();
		var strings = config && config.strings ? config.strings : {};
		var state = bulkCheckState();
		var $toggles = $('.ic-ai-bulk-check tr.ic-ai-check-row[data-type="replace"] input.ic-ai-check-toggle');
		var $tick = $('.ic-ai-bulk-check .ic-ai-bulk-tick');
		var allOn = $toggles.length > 0 && $toggles.filter(':checked').length === $toggles.length;

		$('.ic-ai-bulk-check .ic-ai-bulk-apply')
			.text(pdfFormat(strings.apply, [bulkCheckCountText(strings.changes, state.changes), bulkCheckCountText(strings.products, state.products.length)]))
			.prop('disabled', state.changes < 1);
		$tick.prop('hidden', !$toggles.length).text(allOn ? String($tick.attr('data-untick') || '') : String($tick.attr('data-tick') || ''));

		return state;
	}

	function bulkCheckRow($input) {
		var $row = $input.closest('tr.ic-ai-check-row');
		var on = $input.is(':checked');

		$row.toggleClass('is-on', on && 'replace' === String($row.attr('data-type') || ''));
		$row.find('.ic-ai-bulk-will').prop('hidden', !on);
	}

	function bulkCheckPost(data) {
		var config = bulkCheckConfig();
		var params = new URLSearchParams(window.location.search);

		return $.post(icAIAdmin.ajaxUrl, $.extend({
			nonce: icAIAdmin.nonce,
			target_key: targetKey(config ? config.targetKey : ''),
			scope: config ? String(config.scope || '') : '',
			view: params.get('view') || '',
			field: params.get('field') || '',
			paged: params.get('paged') || ''
		}, data));
	}

	function bulkCheckError(xhr, response) {
		var body = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : (response && response.data ? response.data : null);

		$('.ic-ai-bulk-check .ic-ai-bulk-error').remove();
		$('.ic-ai-bulk-check .ic-ai-bulk-feedback').append('<div class="notice notice-error inline ic-ai-bulk-error"><p>' + escapeHtml(body && body.message ? body.message : icAIAdmin.messages.error) + '</p></div>');

		return body;
	}

	var bulkCheckDirty = false;

	function bulkCheckNavigate(url) {
		var target = safeNavigationUrl(url);

		bulkCheckDirty = false;
		if (target) {
			window.location.assign(target);
		} else {
			window.location.reload();
		}
	}

	function applyBulkCheck($button) {
		var config = bulkCheckConfig();
		var state = bulkCheckState();
		var items = state.products.map(function (product) {
			var item = $.extend({}, product.item);

			delete item.count;
			return item;
		});

		if (!items.length) {
			return;
		}
		$button.prop('disabled', true);
		bulkCheckPost({ action: 'ic_ai_bulk_check_apply', items: JSON.stringify(items) }).done(function (response) {
			var payload = response && response.success && response.data ? response.data : null;
			var feedback = [];

			if (!payload) {
				$button.prop('disabled', false);
				bulkCheckError(null, response);
				return;
			}
			bulkCheckDirty = false;
			// One feedback event per product that was applied and had picked rows, as on the review tab.
			// Stored and sent from the next page, so it opens as soon as the apply answers.
			state.products.forEach(function (product) {
				var result = payload.products ? payload.products[String(product.item.id)] : null;

				if (!result || 'applied' !== result.state) {
					return;
				}
				feedback.push($.extend({
					targetKey: targetKey(config ? config.targetKey : ''),
					objectId: product.item.id,
					operation: 'classify',
					surface: 'review'
				}, sourceCheckDecisions(product.rows, null, Array.isArray(result.skipped_keys) ? result.skipped_keys.map(String) : [])));
			});
			queueSourceFeedback(feedback);
			bulkCheckNavigate(payload.url);
		}).fail(function (xhr) {
			var body = bulkCheckError(xhr, null);

			$button.prop('disabled', false);
			if (body && body.code === 'ic_ai_review_locked' && body.list_url) {
				$button.prop('disabled', true);
			}
		});
	}

	function bindBulkCheckInteractions() {
		if (!bulkCheckConfig() || !$('.ic-ai-bulk-check').length) {
			return;
		}
		$('.ic-ai-bulk-check tr.ic-ai-check-row input.ic-ai-check-toggle').each(function () {
			bulkCheckRow($(this));
		});
		updateBulkCheckApply();
		$(document).on('change', '.ic-ai-bulk-check tr.ic-ai-check-row input', function () {
			bulkCheckDirty = true;
			if ($(this).hasClass('ic-ai-check-toggle')) {
				bulkCheckRow($(this));
			}
			updateBulkCheckApply();
		});
		$(document).on('click', '.ic-ai-bulk-check .ic-ai-bulk-tick', function (event) {
			var $toggles = $('.ic-ai-bulk-check tr.ic-ai-check-row[data-type="replace"] input.ic-ai-check-toggle');
			var on = $toggles.filter(':checked').length !== $toggles.length;

			event.preventDefault();
			bulkCheckDirty = true;
			$toggles.prop('checked', on).each(function () {
				bulkCheckRow($(this));
			});
			updateBulkCheckApply();
		});
		$(document).on('change', '.ic-ai-bulk-check .ic-ai-bulk-field', function () {
			var url = String($(this).attr('data-url') || '');
			var value = String($(this).val() || '');

			if (!url) {
				return;
			}
			url = new URL(url, window.location.origin);
			if (value) {
				url.searchParams.set('field', value);
			}
			bulkCheckNavigate(url.toString());
		});
		$(document).on('click', '.ic-ai-bulk-check .ic-ai-bulk-apply', function (event) {
			event.preventDefault();
			if (!$(this).prop('disabled')) {
				applyBulkCheck($(this));
			}
		});
		$(document).on('click', '.ic-ai-bulk-check .ic-ai-bulk-keep', function (event) {
			var $body = $(this).closest('tbody.ic-ai-bulk-product');

			event.preventDefault();
			bulkCheckPost({ action: 'ic_ai_bulk_check_keep', post_id: Number($body.attr('data-post-id') || 0), fingerprint: String($body.attr('data-fingerprint') || '') }).done(function (response) {
				if (response && response.success && response.data) {
					bulkCheckNavigate(response.data.url);
					return;
				}
				bulkCheckError(null, response);
			}).fail(function (xhr) {
				var body = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;

				if (xhr && 409 === xhr.status && body && body.url) {
					bulkCheckNavigate(body.url);
					return;
				}
				bulkCheckError(xhr, null);
			});
		});
		$(document).on('click', '.ic-ai-bulk-check .ic-ai-bulk-undo', function (event) {
			var $link = $(this);

			event.preventDefault();
			if ($link.attr('aria-disabled')) {
				return;
			}
			$link.attr('aria-disabled', 'true');
			bulkCheckPost({ action: 'ic_ai_bulk_check_undo', batch: String($link.attr('data-batch') || '') }).done(function (response) {
				if (response && response.success && response.data) {
					bulkCheckNavigate(response.data.url);
					return;
				}
				$link.removeAttr('aria-disabled');
				bulkCheckError(null, response);
			}).fail(function (xhr) {
				$link.removeAttr('aria-disabled');
				bulkCheckError(xhr, null);
			});
		});
		// The browser's own leave warning, only after the user changed a pick and changes wait.
		$(window).on('beforeunload', function (event) {
			if (bulkCheckDirty && bulkCheckState().changes > 0) {
				event.preventDefault();
				event.returnValue = '';
				return '';
			}
		});
	}

	$(function () {
		bindSourceInteractions();
		bindSourceReviewInteractions();
		bindReviewCheckInteractions();
		if (icAIAdmin.savedPreview && typeof icAIAdmin.savedPreview === 'object') {
			$('.ic-ai-metabox').each(function () {
				if (sourceBox($(this)) && sourceConfig().view) {
					renderPreviewResults($(this).find('.ic-ai-preview-results'), $.extend({}, icAIAdmin.savedPreview, { source: sourceConfig().view }));
					return;
				}
				renderPreviewResults($(this).find('.ic-ai-preview-results'), icAIAdmin.savedPreview);
			});
		}

		initReviewQuestionBox();

		$('.ic-ai-metabox[data-ic-ai-site-paused]').each(function () {
			applySitePause($(this));
		});
		// Runs after the per-flow .fail/.always handlers of the refused request.
		$(document).ajaxError(function (event, xhr) {
			var data = xhr && xhr.responseJSON && xhr.responseJSON.data ? xhr.responseJSON.data : null;

			if (data && 'ic_ai_site_address_changed' === data.code && data.site_address_html) {
				pauseForSiteAddress(String(data.site_address_html));
			}
		});

		$(document).on('click', '.ic-ai-preview-button', function () {
			var $box = $(this).closest('.ic-ai-metabox');
			var formData;

			if (window.tinymce) {
				tinymce.triggerSave();
			}

			formData = editorFormData($box);
			if (sourceBox($box)) {
				$box.data('icAiSourceParams', sourceRequestParams($box, ''));
			}
			clearQueuedRetry($box, false);
			submitPreviewRequest($box, formData);
		});

		$(document).on('click', '.ic-ai-preview-retry-now', function () {
			var $box = $(this).closest('.ic-ai-metabox');
			var state = $box.data('icAiQueuedRetry');

			if (!state || !state.formData) {
				return;
			}

			clearQueuedRetry($box, false);
			submitPreviewRequest($box, state.formData, state.jobId);
		});

		$(document).on('click', '.ic-ai-single-preview-retry-now', function () {
			var $container = $(this).closest('.ic-ai-question-box, .ic-ai-list-cell, .ic-ai-review-card');
			var state = $container.data('icAiSinglePreviewRetry');

			if (!state || typeof state.retryCallback !== 'function') {
				return;
			}

			clearSinglePreviewRetry($container);
			state.retryCallback(state.jobId);
		});

		$(document).on('click', '.ic-ai-question-reopen', function () {
			var $box = $(this).closest('.ic-ai-question-box');
			var state = $box.data('icAiQuestionState');

			if (!state) {
				return;
			}

			renderQuestionBox($box, state.questions, {
				answers: state.answers,
				postId: state.postId,
				formData: state.formData,
				context: state.context,
				$results: state.$results
			});
		});

		$(document).on('click', '.ic-ai-apply-selected', function () {
			var $results = $(this).closest('.ic-ai-preview-results');
			var fields = $results.data('aiFields') || {};
			var requests = [];

			var choices = $results.data('aiSourceChoices') || {};

			$results.find('.ic-ai-preview-field').each(function () {
				var $field = $(this);
				var fieldKey = $field.data('field-key');
				var config = icAIAdmin.fields[fieldKey] || sourceFillConfig($results, fieldKey);
				var choice = $field.is('[data-ic-ai-choice]') && Object.prototype.hasOwnProperty.call(choices, String(fieldKey)) ? choices[String(fieldKey)] : null;
				var picked;

				if ($field.is('[data-ic-ai-choice]')) {
					picked = String($field.find('input[type="radio"]:checked').val() || '');
					if (choice && /^[0-9]+$/.test(picked) && choice.options[Number(picked)]) {
						requests.push(applyField(String(fieldKey), choice.config, String(choice.options[Number(picked)].value)));
					}
					return;
				}
				if (!config || !$field.find('.ic-ai-apply-toggle').is(':checked') || !Object.prototype.hasOwnProperty.call(fields, fieldKey) || isEmptySuggestion(fields[fieldKey])) {
					return;
				}

				requests.push(applyField(fieldKey, config, fields[fieldKey]));
			});

			$results.find('.ic-ai-apply-feedback').remove();

			$.when.apply($, requests).done(function () {
				var feedback = { decisions: {}, statuses: {} };

				$results.append('<p class="description ic-ai-apply-feedback">' + escapeHtml(icAIAdmin.messages.applied) + '</p>');
				$results.find('.ic-ai-source-row[data-field-key], .ic-ai-source-choice[data-ic-ai-choice]').each(function () {
					var $field = $(this);
					var key = String($field.data('field-key') || '');

					if (!key) {
						return;
					}
					if ($field.is('[data-ic-ai-choice]')) {
						feedback.decisions[key] = /^[0-9]+$/.test(String($field.find('input[type="radio"]:checked').val() || '')) ? 'applied' : 'kept';
						return;
					}
					feedback.decisions[key] = $field.find('.ic-ai-apply-toggle').is(':checked') ? 'applied' : 'rejected';
				});
				sendSourceFeedback($.extend({
					targetKey: targetKey($results.closest('.ic-ai-metabox').data('target-key')),
					objectId: icAIAdmin.postId,
					operation: 'enhance',
					surface: 'sidebar'
				}, feedback));
			}).fail(function () {
				$results.append('<p class="notice notice-error inline ic-ai-apply-feedback">' + escapeHtml(icAIAdmin.messages.error) + '</p>');
			});
		});

		$(document).on('click', '.ic-ai-question-suggestion', function () {
			$(this).closest('.ic-ai-question').find('.ic-ai-question-custom').first().val($(this).text());
		});

		$(document).on('click', '.ic-ai-question-next', function () {
			var $container = $(this).closest('.ic-ai-question-box');
			var answer = $.trim($(this).closest('.ic-ai-question').find('.ic-ai-question-custom').first().val() || '');

			advanceQuestion($container, answer);
		});

		$(document).on('click', '.ic-ai-question-refine-confirm', function () {
			var $container = $(this).closest('.ic-ai-question-box');
			if (!$(this).prop('disabled')) {
				submitQuestionAnswers($container);
			}
		});

		$(document).on('click', '.ic-ai-question-skip', function () {
			var $container = $(this).closest('.ic-ai-question-box');

			advanceQuestion($container, '');
		});

		relocateListPanel();
		bindListInteractions();
		bindReviewInteractions();
		bindBulkCheckInteractions();
	});

	function initReviewQuestionBox() {
		var review = reviewScreen();

		if (!review) {
			return;
		}

		var saved = icAIAdmin.savedPreview;
		var questions = saved && typeof saved === 'object' ? normalizedQuestions(saved) : [];

		if (!questions.length) {
			return;
		}

		var postId = Number(review.currentPostId || 0);
		var $box = $('.ic-ai-review-card[data-object-id="' + postId + '"], .ic-ai-review-card[data-post-id="' + postId + '"]').find('.ic-ai-question-box').first();
		if (!$box.length) {
			$box = $('.ic-ai-question-box').first();
		}
		if (!$box.length) {
			return;
		}

		renderQuestionBox($box, questions, {
			answers: saved.qa_answers && typeof saved.qa_answers === 'object' ? saved.qa_answers : {},
			postId: postId,
			// Signals ajax_submit_answers() to refine the review DRAFT (not the live
			// post). The review flow inits with an empty formData; submitQuestionAnswers()
			// then gathers the CURRENT review draft field values (saved draft plus the
			// reviewer's in-progress edits) and posts them as review_fields so the refine
			// uses exactly what the reviewer currently sees rather than stale content.
			context: 'review',
			formData: ''
		});
	}
}(jQuery));
