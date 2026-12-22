/* Novemberkind Produkte, Produktformular: Speichern, Fotos verkleinern und hochladen. */
(() => {
	'use strict';

	// Wartezeit nach der letzten Eingabe, bevor die Beschreibung neu aus der Vorlage entsteht
	const PREVIEW_DELAY_MS = 400;
	// iOS meldet die neue Breite erst kurz nach dem Drehen
	const RELAYOUT_DELAY_MS = 300;
	const MS_PER_MINUTE = 60 * 1000;

	const base = window.novemberkindBasis;
	const form = document.querySelector('[data-nkp-form]');
	if (!base || !form) {
		return;
	}

	const { config, showToast, post } = base;
	const i18n = { ...config.i18n, ...window.novemberkindProdukte?.i18n };
	const controller = base.formController(form);
	const gallery = form.querySelector('[data-nkp-gallery]');
	const galleryAdd = form.querySelector('[data-nkp-gallery-add]');
	const galleryTemplate = document.querySelector('[data-nkp-gallery-item]');

	// ---------------------------------------------------------------- Fotos

	function addGalleryPhotos(files) {
		files.forEach((file) => {
			const photo = galleryTemplate.content.firstElementChild.cloneNode(true);
			gallery.insertBefore(photo, galleryAdd);
			base.uploadInto(controller, photo, file).then((ok) => ok || photo.remove());
		});
	}

	base.onPhotoFiles(form, (dropzone, images) => {
		if (dropzone.hasAttribute('data-nkp-gallery-add')) {
			addGalleryPhotos(images);
		} else {
			base.uploadInto(controller, dropzone.closest('.nkp-photo'), images[0]);
		}
	});

	form.addEventListener('click', (event) => {
		const remove = event.target.closest('[data-nkp-remove]');
		if (!remove) {
			return;
		}
		const photo = remove.closest('.nkp-photo');
		if (photo.hasAttribute('data-nkp-main-photo')) {
			base.clearPhoto(photo);
		} else {
			photo.remove();
		}
		markDirty();
	});

	// ---------------------------------------------------------------- Speichern

	function markDirty() {
		controller.dirty = true;
	}

	// Vorschau, wie das Produkt im Shop heißen wird
	const motifInput = form.elements.motif;
	const namePreview = form.querySelector('[data-nkp-name-preview]');
	motifInput?.addEventListener('input', () => {
		const motif = motifInput.value.trim();
		namePreview.hidden = motif === '';
		namePreview.querySelector('strong').textContent = motifInput.dataset.nkpNamePattern.replace('%s', motif);
	});

	function renderBackups(backups) {
		const section = document.querySelector('[data-nkp-backups]');
		if (!section || !backups) {
			return;
		}
		const link = (href, text, newTab) => {
			const a = document.createElement('a');
			a.href = href;
			a.textContent = text;
			if (newTab) {
				a.target = '_blank';
				a.rel = 'noopener';
			}
			return a;
		};
		section.querySelector('[data-nkp-backup-list]').replaceChildren(...backups.map((backup) => {
			const item = document.createElement('li');
			const date = document.createElement('span');
			date.textContent = backup.date;
			item.append(date, link(backup.view, i18n.view, true), link(backup.download, i18n.download, false));
			return item;
		}));
		section.hidden = backups.length === 0;
	}

	// Der Server vergleicht den Bestand mit dem beim Öffnen, damit Verkäufe in der Zwischenzeit nicht verloren gehen
	const STOCK_FIELDS = ['stock', 'stock_a4'].filter((name) => form.elements[name]);
	const sentStock = {};
	controller.beforeSend(() => STOCK_FIELDS.forEach((name) => { sentStock[name] = form.elements[name].value; }));
	controller.onFailed = (error) => STOCK_FIELDS.forEach((name) => {
		const current = error.data?.stock?.[name];
		if (current !== undefined) {
			form.elements[`${name}_original`].value = current;
		}
	});

	function applyStock(stock) {
		STOCK_FIELDS.forEach((name) => {
			// Eine Eingabe während des Speicherns bleibt stehen
			if (form.elements[name].value === sentStock[name]) {
				form.elements[name].value = stock[name];
			}
			form.elements[`${name}_original`].value = stock[name];
		});
	}

	function applySaved(data) {
		renderBackups(data.backups);
		applyStock(data.stock);
		form.elements.product_id.value = data.id;

		const title = document.querySelector('[data-nkp-title]');
		title.textContent = data.name;
		document.title = document.title.replace(/^.*?(?= · )/, () => data.name);

		const viewLink = document.querySelector('[data-nkp-view-link]');
		if (data.viewUrl) {
			viewLink.href = data.viewUrl;
			viewLink.hidden = false;
		}
		document.querySelector('[data-nkp-another]').hidden = false;

		window.history.replaceState(null, '', `${config.appUrl}${data.id}/`);
	}

	// ---------------------------------------------------------------- Beschreibung

	const description = form.querySelector('[data-nkp-description]');
	const editor = form.querySelector('[data-nkp-editor]');
	let previewTimer;
	let previewRequest = 0;

	function setCustom(custom) {
		description.dataset.custom = custom ? '1' : '0';
		form.elements.description_custom.value = custom ? '1' : '0';
	}

	async function refreshDescription() {
		if (description.dataset.custom === '1') {
			return;
		}
		const request = ++previewRequest;
		try {
			const data = await post('novemberkind_produkte_preview', new FormData(form));
			// Nur die Antwort auf die letzte Anfrage zählt, und nur ohne eigene Änderung dazwischen
			if (request === previewRequest && description.dataset.custom !== '1') {
				setEditorHTML(data.html);
			}
		} catch {
			// Die Vorschau ist eine Hilfe. Schlägt sie fehl, bleibt der bisherige Text stehen.
		}
	}

	base.initEditor(editor, form.querySelectorAll('[data-nkp-command]'));

	// Überschriften aus Vorlage oder Vorschlag. Andere entstehen nur versehentlich beim Zusammenfügen von Absätzen.
	let headings = new Set();
	function setEditorHTML(html) {
		editor.innerHTML = html;
		headings = new Set([...editor.querySelectorAll('h3')].map((h) => h.textContent.trim()));
	}
	setEditorHTML(editor.innerHTML);

	// Macht versehentliche Überschriften wieder zu Absätzen, ohne dass die Einfügemarke verloren geht
	function fixHeadings() {
		const strays = [...editor.querySelectorAll('h3')].filter((h) => !headings.has(h.textContent.trim()));
		if (!strays.length) {
			return;
		}
		const selection = window.getSelection();
		const range = selection.rangeCount ? selection.getRangeAt(0) : null;
		const points = range && [[range.startContainer, range.startOffset], [range.endContainer, range.endOffset]];
		strays.forEach((heading) => {
			const paragraph = base.renameElement(heading, 'p');
			points?.forEach((point) => {
				if (point[0] === heading) {
					point[0] = paragraph;
				}
			});
		});
		if (points && points.every(([node]) => editor.contains(node))) {
			selection.setBaseAndExtent(points[0][0], points[0][1], points[1][0], points[1][1]);
		}
	}

	// Einheitliches HTML für den Shop: strong und em ohne Stile der Browser, Überschriften nur aus Vorlage oder Vorschlag
	function cleanHTML() {
		const copy = editor.cloneNode(true);
		copy.querySelectorAll('h3').forEach((h) => {
			if (!headings.has(h.textContent.trim())) {
				base.renameElement(h, 'p');
			}
		});
		base.cleanInline(copy);
		copy.querySelectorAll('[style]').forEach((element) => element.removeAttribute('style'));
		base.unwrapEmpty(copy, 'strong, em');
		base.plainSpaces(copy);
		return copy.innerHTML;
	}

	editor.addEventListener('input', () => {
		fixHeadings();
		setCustom(true);
	});

	form.querySelector('[data-nkp-description-reset]').addEventListener('click', () => {
		if (description.dataset.custom === '1' && !window.confirm(i18n.resetText)) {
			return;
		}
		setCustom(false);
		markDirty();
		refreshDescription();
	});

	function scheduleRefresh(event) {
		if (event.target.closest('[data-nkp-editor]') || event.target.type === 'file') {
			return;
		}
		clearTimeout(previewTimer);
		previewTimer = setTimeout(refreshDescription, PREVIEW_DELAY_MS);
	}

	form.addEventListener('input', scheduleRefresh);
	form.addEventListener('change', scheduleRefresh);

	// ---------------------------------------------------------------- Geplant online stellen

	const schedule = form.querySelector('[data-nkp-schedule]');
	form.querySelectorAll('input[name="status"]').forEach((radio) => radio.addEventListener('change', () => {
		const planned = form.elements.status.value === 'future';
		schedule.hidden = !planned;
		schedule.disabled = !planned;
		if (planned) {
			// Frühestes Datum ist heute in der Zeit des Geräts; den genauen Zeitpunkt prüft der Server
			const today = new Date(Date.now() - new Date().getTimezoneOffset() * MS_PER_MINUTE);
			form.elements.publish_date.min = today.toISOString().split('T')[0];
			form.elements.publish_date.focus();
		}
	}));

	// ---------------------------------------------------------------- Karten in A4

	const a4Toggle = form.querySelector('[data-nkp-a4-toggle]');
	a4Toggle?.addEventListener('change', () => {
		const fields = form.querySelector('[data-nkp-a4-fields]');
		fields.classList.toggle('is-off', !a4Toggle.checked);
		// Gesperrte Angebotspreise aus der WooCommerce-Maske bleiben gesperrt
		fields.querySelectorAll('input:not([data-nkp-locked])').forEach((input) => { input.disabled = !a4Toggle.checked; });
	});

	// ---------------------------------------------------------------- Vorschlag von Claude

	const suggestButton = form.querySelector('[data-nkp-suggest]');
	const dialog = document.querySelector('[data-nkp-suggestion]');
	let suggestion = null;

	suggestButton?.addEventListener('click', async () => {
		if (!controller.ready()) {
			return;
		}
		suggestButton.disabled = true;
		suggestButton.textContent = i18n.suggesting;
		try {
			form.elements.description.value = cleanHTML();
			suggestion = await post('novemberkind_produkte_suggest', new FormData(form));
			dialog.querySelector('[data-nkp-suggestion-mode]').textContent = suggestion.mode === 'neu' ? i18n.modeNew : i18n.modeImproved;
			dialog.querySelector('[data-nkp-suggestion-title]').textContent = suggestion.title;
			const chips = dialog.querySelector('[data-nkp-suggestion-tags]');
			chips.replaceChildren(...suggestion.tags.map((tag) => {
				const chip = document.createElement('span');
				chip.className = 'nkp-chip';
				chip.textContent = tag;
				return chip;
			}));
			// Vom Server mit Suggestions::clean_html() bereinigt
			dialog.querySelector('[data-nkp-suggestion-description]').innerHTML = suggestion.description;
			dialog.querySelectorAll('[data-nkp-take]').forEach((box) => { box.checked = true; });
			dialog.showModal();
		} catch (error) {
			showToast(error.message, 'error');
		} finally {
			suggestButton.disabled = false;
			suggestButton.textContent = i18n.suggest;
		}
	});

	dialog?.addEventListener('close', () => {
		if (dialog.returnValue !== 'apply' || !suggestion) {
			return;
		}
		const take = (part) => dialog.querySelector(`[data-nkp-take="${part}"]`).checked;
		if (take('description')) {
			setCustom(true);
			setEditorHTML(suggestion.description);
		}
		if (take('tags')) {
			form.elements.tags.value = suggestion.tags.join(', ');
		}
		if (take('title')) {
			motifInput.value = suggestion.title;
			motifInput.dispatchEvent(new Event('input', { bubbles: true }));
		}
		markDirty();
	});

	// ---------------------------------------------------------------- Speichern

	controller.action = 'novemberkind_produkte_save';
	controller.beforeSend(() => {
		form.elements.description.value = cleanHTML();
	});
	controller.onSaved = (data) => {
		applySaved(data);
		showToast(data.message);
	};

	// Safari rechnet Felder mit festem Seitenverhältnis nach dem Drehen nicht immer neu
	const relayoutPhotos = () => {
		form.querySelectorAll('.nkp-photo').forEach((photo) => {
			photo.style.aspectRatio = 'auto';
			void photo.offsetWidth;
			photo.style.aspectRatio = '';
		});
	};
	window.addEventListener('orientationchange', () => setTimeout(relayoutPhotos, RELAYOUT_DELAY_MS));
	window.screen.orientation?.addEventListener('change', () => setTimeout(relayoutPhotos, RELAYOUT_DELAY_MS));
})();
