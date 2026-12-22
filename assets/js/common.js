/* Novemberkind Produkte, gemeinsame Teile aller Seiten: Speicher im Browser, Meldungen, Anfragen an den Server, Fotos, Fehler am Feld, Editor. */
(() => {
	'use strict';

	const config = window.novemberkindConfig ?? { i18n: {} };
	const TOAST_MS = 4000;
	// Fehler bleiben länger stehen, damit man sie in Ruhe lesen kann
	const TOAST_ERROR_MS = 8000;

	// Speicher im Browser, localStorage oder mit area = 'sessionStorage'. Ist er gesperrt, etwa im privaten Modus,
	// gilt der Standardwert und nichts wird gemerkt. get und set speichern Text, getJSON und setJSON Listen und Objekte.
	const storage = {
		get(key, fallback = null, area = 'localStorage') {
			try {
				return window[area].getItem(key) ?? fallback;
			} catch {
				return fallback;
			}
		},
		set(key, value, area = 'localStorage') {
			try {
				window[area].setItem(key, value);
			} catch {
				// siehe oben
			}
		},
		remove(key, area = 'localStorage') {
			try {
				window[area].removeItem(key);
			} catch {
				// siehe oben
			}
		},
		getJSON(key, fallback, area = 'localStorage') {
			try {
				return JSON.parse(storage.get(key, null, area)) ?? fallback;
			} catch {
				return fallback;
			}
		},
		setJSON(key, value, area = 'localStorage') {
			storage.set(key, JSON.stringify(value), area);
		},
	};

	// Kurze Meldung unten auf der Seite; type ist success, info oder error. Fehler bleiben länger stehen.
	let toastTimer;
	function showToast(message, type = 'success') {
		const toast = document.querySelector('[data-nkp-toast]');
		if (!toast) {
			return;
		}
		toast.textContent = message;
		toast.className = `nkp-toast nkp-toast--${type}`;
		toast.hidden = false;
		clearTimeout(toastTimer);
		toastTimer = setTimeout(() => { toast.hidden = true; }, type === 'error' ? TOAST_ERROR_MS : TOAST_MS);
	}

	// Schickt eine AJAX-Aktion mit Nonce an den Server und liefert die Daten der Antwort.
	// Ein Fehler trägt die Meldung für den Hinweis und die Meldungen je Feld in error.fields.
	async function post(action, body) {
		const { i18n } = config;
		body.append('action', action);
		body.append('nonce', config.nonce);

		let response;
		try {
			response = await fetch(config.ajaxUrl, { method: 'POST', body, credentials: 'same-origin' });
		} catch {
			throw new Error(i18n.networkError);
		}

		const json = await response.json().catch(() => null);
		if (!json) {
			// admin-ajax.php antwortet ohne Anmeldung mit „0“ und Status 400
			throw new Error(response.status === 400 ? i18n.loggedOut : i18n.networkError);
		}
		if (!json.success) {
			const error = new Error(json.data?.message ?? i18n.networkError);
			error.fields = json.data?.fields ?? {};
			error.data = json.data ?? {};
			throw error;
		}
		return json.data;
	}

	// Verkleinert ein Foto im Browser und lädt es in die Mediathek; liefert id, url (Vorschau) und full
	async function upload(file) {
		const { blob, name } = await window.novemberkindBilder.resize(file, {
			maxWidth: config.maxWidth,
			maxBytes: config.maxUploadBytes,
			unreadable: config.i18n.unreadable,
		});
		const body = new FormData();
		body.append('file', blob, name);
		return post('novemberkind_produkte_upload', body);
	}

	// Ob eine Datei ein Foto ist, auch HEIC vom iPhone
	const isImage = (file) => window.novemberkindBilder.isImage(file);

	// Entfernt alle Fehlermeldungen und Markierungen am Feld
	function clearFieldErrors(form) {
		form.querySelectorAll('[data-error-for]').forEach((el) => {
			el.hidden = true;
			el.textContent = '';
		});
		form.querySelectorAll('[aria-invalid]').forEach((el) => el.removeAttribute('aria-invalid'));
	}

	// Zeigt die Meldungen je Feld unter den Feldern und setzt den Fokus auf das erste fehlerhafte Feld
	function showFieldErrors(form, fields) {
		let firstInput = null;
		let firstError = null;
		Object.entries(fields ?? {}).forEach(([name, message]) => {
			const error = form.querySelector(`[data-error-for="${name}"]`);
			if (error) {
				error.textContent = message;
				error.hidden = false;
				firstError ??= error;
			}
			// Datum und Uhrzeit melden Fehler unter dem gemeinsamen Namen, z. B. start für start_date
			const input = form.elements[`${name}_date`] ?? form.elements[name];
			if (input instanceof HTMLInputElement && input.type !== 'hidden') {
				input.setAttribute('aria-invalid', 'true');
				firstInput ??= input;
			}
		});
		// Auswahlfelder, Kategorien und Produkte haben kein einzelnes Eingabefeld, dort zum Hinweis scrollen
		if (firstInput) {
			firstInput.focus();
		} else {
			firstError?.scrollIntoView({ behavior: 'smooth', block: 'center' });
		}
	}

	// Ersetzt ein Element durch ein gleichwertiges mit anderem Tag, der Inhalt bleibt
	function renameElement(element, tag) {
		const replacement = document.createElement(tag);
		replacement.append(...element.childNodes);
		element.replaceWith(replacement);
		return replacement;
	}

	// Macht aus b, i und Stil-Spans der Browser strong und em
	function cleanInline(root) {
		root.querySelectorAll('b').forEach((b) => renameElement(b, 'strong'));
		root.querySelectorAll('i').forEach((i) => renameElement(i, 'em'));
		root.querySelectorAll('span, font').forEach((span) => {
			let inner = [...span.childNodes];
			// Nur echte Formatierung übernehmen, Schriftgrößen stammen vom Zusammenfügen mit einer Überschrift
			if (!span.style.fontSize) {
				if (/^(bold|[6-9]00)$/.test(span.style.fontWeight)) {
					const strong = document.createElement('strong');
					strong.append(...inner);
					inner = [strong];
				}
				if (span.style.fontStyle === 'italic') {
					const em = document.createElement('em');
					em.append(...inner);
					inner = [em];
				}
			}
			span.replaceWith(...inner);
		});
	}

	// Entfernt Auszeichnungen ohne sichtbaren Text und behält ihren Inhalt
	function unwrapEmpty(root, selector) {
		root.querySelectorAll(selector).forEach((element) => {
			if (!element.textContent.trim()) {
				element.replaceWith(...element.childNodes);
			}
		});
	}

	// Ersetzt geschützte Leerzeichen der Browser durch normale
	function plainSpaces(root) {
		root.normalize();
		const walker = document.createTreeWalker(root, NodeFilter.SHOW_TEXT);
		while (walker.nextNode()) {
			walker.currentNode.textContent = walker.currentNode.textContent.replace(/ /g, ' ');
		}
	}

	// Richtet einen Editor ein: Absätze, Einfügen als reiner Text, gemerkte Markierung und Knöpfe. Ein Knopf ruft
	// execCommand mit seinem data-nkp-command auf oder den gleichnamigen Eintrag aus commands;
	// liefert der false, ist nichts geändert. Safari verliert die Markierung beim Klick auf einen Knopf trotz preventDefault.
	function initEditor(editor, buttons = [], commands = {}) {
		document.execCommand('defaultParagraphSeparator', false, 'p');
		document.execCommand('styleWithCSS', false, false);

		editor.addEventListener('paste', (event) => {
			event.preventDefault();
			document.execCommand('insertText', false, event.clipboardData.getData('text/plain'));
		});

		const state = { range: null };
		document.addEventListener('selectionchange', () => {
			const selection = window.getSelection();
			if (selection.rangeCount && editor.contains(selection.getRangeAt(0).commonAncestorContainer)) {
				state.range = selection.getRangeAt(0).cloneRange();
			}
		});
		state.restore = () => {
			const { range } = state;
			editor.focus();
			if (range) {
				const selection = window.getSelection();
				selection.removeAllRanges();
				selection.addRange(range);
			}
		};

		buttons.forEach((button) => {
			// mousedown statt click, damit der Fokus im Text bleibt
			button.addEventListener('mousedown', (event) => {
				event.preventDefault();
				if (!editor.isContentEditable) {
					return;
				}
				const command = button.dataset.nkpCommand;
				if (commands[command]) {
					if (commands[command](state) === false) {
						return;
					}
				} else {
					state.restore();
					document.execCommand(command);
				}
				editor.dispatchEvent(new Event('input', { bubbles: true }));
			});
		});
		return state;
	}

	// Cmd+S / Strg+S speichert, statt die Seite herunterzuladen
	function onSaveShortcut(save) {
		document.addEventListener('keydown', (event) => {
			if ((event.metaKey || event.ctrlKey) && event.key.toLowerCase() === 's') {
				event.preventDefault();
				save();
			}
		});
	}

	// Fragt beim Verlassen der Seite nach, solange isDirty() true liefert
	function warnUnsaved(isDirty) {
		window.addEventListener('beforeunload', (event) => {
			if (isDirty()) {
				event.preventDefault();
				event.returnValue = config.i18n.unsaved;
			}
		});
	}

	// Zeigt ein Foto sofort in einem .nkp-photo-Feld, lädt es hoch und trägt die ID ins versteckte Feld ein
	async function uploadInto(controller, photo, file) {
		const image = photo.querySelector('.nkp-photo__image');
		const idInput = photo.querySelector('input[type="hidden"]');
		const previousSrc = image.getAttribute('src');
		const hadImage = photo.classList.contains('has-image');

		const preview = URL.createObjectURL(file);
		image.removeAttribute('srcset');
		image.src = preview;
		image.hidden = false;
		photo.classList.add('has-image', 'is-uploading');

		try {
			const data = await controller.upload(file);
			idInput.value = data.id;
			image.src = data.url;
			controller.dirty = true;
			return true;
		} catch (error) {
			if (hadImage) {
				image.src = previousSrc;
			} else {
				photo.classList.remove('has-image');
				image.hidden = true;
			}
			showToast(error.message, 'error');
			return false;
		} finally {
			URL.revokeObjectURL(preview);
			photo.classList.remove('is-uploading');
		}
	}

	// Auswahl, Ziehen und Ablegen auf den Dropzonen eines Formulars; handle bekommt die Zone und die Fotos
	function onPhotoFiles(form, handle) {
		form.querySelectorAll('[data-nkp-dropzone]').forEach((dropzone) => {
			const input = dropzone.querySelector('[data-nkp-file]');
			const accept = (files) => {
				const images = [...files].filter(isImage);
				if (images.length) {
					handle(dropzone, images);
				}
			};
			input.addEventListener('change', () => {
				accept(input.files);
				input.value = '';
			});
			dropzone.addEventListener('dragover', (event) => {
				event.preventDefault();
				dropzone.classList.add('is-dragover');
			});
			dropzone.addEventListener('dragleave', () => dropzone.classList.remove('is-dragover'));
			dropzone.addEventListener('drop', (event) => {
				event.preventDefault();
				dropzone.classList.remove('is-dragover');
				accept(event.dataTransfer.files);
			});
		});
	}

	// Leert das Hauptfoto-Feld, ohne es zu entfernen
	function clearPhoto(photo) {
		photo.classList.remove('has-image');
		photo.querySelector('input[type="hidden"]').value = '';
		photo.querySelector('.nkp-photo__image').hidden = true;
	}

	const controllers = new WeakMap();

	// Steuert ein Formular mit Speichern: merkt ungespeicherte Änderungen und laufende Uploads, sperrt den Knopf beim
	// Senden und zeigt Fehler am Feld. Mehrere Skripte einer Seite bekommen für dasselbe Formular denselben Controller.
	function formController(form) {
		if (controllers.has(form)) {
			return controllers.get(form);
		}
		const submitButton = form.querySelector('[data-nkp-submit]');
		const prepares = [];
		const confirms = [];
		// Zählt Änderungen, damit Eingaben während des Speicherns ungespeichert bleiben
		let changes = 0;
		let saved = 0;
		const controller = {
			get dirty() {
				return changes !== saved;
			},
			set dirty(value) {
				if (value) {
					changes++;
				} else {
					saved = changes;
				}
			},
			uploads: 0,
			saving: false,
			// Aktion und Reaktion auf Erfolg legt das Skript des Formulars fest
			action: '',
			onSaved: () => {},
			// Nach einem Fehler, bekommt den Fehler mit der Antwort des Servers in error.data
			onFailed: () => {},
			// Vor jedem Senden, z. B. um den Editor-Inhalt ins versteckte Feld zu schreiben
			beforeSend(prepare) {
				prepares.push(prepare);
			},
			// Rückfrage vor dem Speichern; liefert sie false, wird nicht gespeichert
			confirmSave(confirm) {
				confirms.push(confirm);
			},
			// Speichern, Testmail und Vorschlag warten, bis alle Fotos hochgeladen sind
			ready() {
				if (controller.uploads > 0) {
					showToast(config.i18n.waitForUpload, 'info');
					return false;
				}
				return true;
			},
			// Lädt ein Foto hoch und zählt es als laufenden Upload
			async upload(file) {
				controller.uploads++;
				try {
					return await upload(file);
				} finally {
					controller.uploads--;
				}
			},
			// Schickt das Formular an eine Aktion; der Knopf ist solange gesperrt. Liefert die Daten oder null.
			async send(action, button, busyText) {
				if (!controller.ready()) {
					return null;
				}
				const label = button?.textContent;
				clearFieldErrors(form);
				prepares.forEach((prepare) => prepare());
				if (button) {
					button.disabled = true;
					button.textContent = busyText;
				}
				try {
					return await post(action, new FormData(form));
				} catch (error) {
					controller.onFailed(error);
					showFieldErrors(form, error.fields);
					showToast(error.message, 'error');
					return null;
				} finally {
					if (button) {
						button.disabled = false;
						button.textContent = label;
					}
				}
			},
			// Speichert über controller.action und ruft bei Erfolg controller.onSaved mit der Antwort
			async save() {
				if (controller.saving || !submitButton || !controller.ready() || !confirms.every((confirm) => confirm() !== false)) {
					return;
				}
				controller.saving = true;
				const sent = changes;
				const data = await controller.send(controller.action, submitButton, config.i18n.saving);
				controller.saving = false;
				if (data) {
					saved = sent;
					controller.onSaved(data);
				}
			},
		};

		const markDirty = (event) => {
			if (!event.target.closest?.('[data-nkp-not-dirty]')) {
				controller.dirty = true;
			}
		};
		form.addEventListener('input', markDirty);
		form.addEventListener('change', markDirty);
		form.addEventListener('submit', (event) => {
			event.preventDefault();
			controller.save();
		});
		onSaveShortcut(() => controller.save());
		warnUnsaved(() => controller.dirty);
		controllers.set(form, controller);
		return controller;
	}

	window.novemberkindBasis = {
		config,
		storage,
		showToast,
		post,
		upload,
		isImage,
		uploadInto,
		onPhotoFiles,
		clearPhoto,
		clearFieldErrors,
		showFieldErrors,
		renameElement,
		cleanInline,
		unwrapEmpty,
		plainSpaces,
		initEditor,
		onSaveShortcut,
		warnUnsaved,
		formController,
	};
})();
