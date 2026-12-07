(function () {
	'use strict';

	var LABELS = window.zmaiCropPicker || {
		heading: 'Adjust square crop',
		instructions: 'Click, drag, or use arrow keys to choose the focal point.',
		zoomLabel: 'Zoom',
		resetLabel: 'Reset to center',
		previewLabel: 'Square preview'
	};

	function clamp(value, min, max) {
		return Math.min(max, Math.max(min, value));
	}

	function formatCoord(value) {
		return Number(value).toFixed(4);
	}

	function initPicker(fileInput) {
		var form = fileInput.form;
		if (!form) {
			return;
		}
		var inputX = form.querySelector('input[name="zmai_crop_x"]');
		var inputY = form.querySelector('input[name="zmai_crop_y"]');
		var inputZoom = form.querySelector('input[name="zmai_crop_zoom"]');
		var mount = form.querySelector('[data-zmai-crop-mount]');
		if (!inputX || !inputY || !inputZoom || !mount) {
			return;
		}

		var state = {
			x: 0.5,
			y: 0.5,
			zoom: 1.0,
			naturalWidth: 0,
			naturalHeight: 0,
			objectUrl: '',
			dragging: false
		};

		var stage = null;
		var sourceImg = null;
		var frameEl = null;
		var previewImg = null;
		var zoomInput = null;
		var zoomValueEl = null;

		function clearCropValues() {
			inputX.value = '';
			inputY.value = '';
			inputZoom.value = '';
		}

		function syncCropValues() {
			var x = Math.round(state.x * 10000) / 10000;
			var y = Math.round(state.y * 10000) / 10000;
			var zoom = Math.round(state.zoom * 10000) / 10000;
			if (x === 0.5 && y === 0.5 && zoom === 1.0) {
				clearCropValues();
				return;
			}
			inputX.value = formatCoord(x);
			inputY.value = formatCoord(y);
			inputZoom.value = formatCoord(zoom);
		}

		function revokeObjectUrl() {
			if (state.objectUrl) {
				URL.revokeObjectURL(state.objectUrl);
				state.objectUrl = '';
			}
		}

		function resetUi() {
			revokeObjectUrl();
			state.x = 0.5;
			state.y = 0.5;
			state.zoom = 1.0;
			state.naturalWidth = 0;
			state.naturalHeight = 0;
			clearCropValues();
			mount.hidden = true;
			while (mount.firstChild) {
				mount.removeChild(mount.firstChild);
			}
			stage = null;
			sourceImg = null;
			frameEl = null;
			previewImg = null;
			zoomInput = null;
			zoomValueEl = null;
		}

		function computeBox(w, h) {
			var sourceSide = Math.min(w, h);
			var minSide = Math.min(32, sourceSide);
			var cropSide = Math.max(1, Math.max(minSide, Math.min(sourceSide, Math.round(sourceSide / state.zoom))));
			var cropX = Math.round((state.x * w) - (cropSide / 2));
			var cropY = Math.round((state.y * h) - (cropSide / 2));
			cropX = clamp(cropX, 0, w - cropSide);
			cropY = clamp(cropY, 0, h - cropSide);
			return { x: cropX, y: cropY, side: cropSide };
		}

		function renderGeometry() {
			if (!state.naturalWidth || !state.naturalHeight || !frameEl || !previewImg || !sourceImg) {
				return;
			}
			var w = state.naturalWidth;
			var h = state.naturalHeight;
			var box = computeBox(w, h);
			var leftPct = (box.x / w) * 100;
			var topPct = (box.y / h) * 100;
			var widthPct = (box.side / w) * 100;
			var heightPct = (box.side / h) * 100;

			frameEl.style.left = leftPct + '%';
			frameEl.style.top = topPct + '%';
			frameEl.style.width = widthPct + '%';
			frameEl.style.height = heightPct + '%';

			// Scale and offset the live square preview thumbnail to mirror the exact crop box.
			var scaleX = w / box.side;
			var scaleY = h / box.side;
			previewImg.style.width = (scaleX * 100) + '%';
			previewImg.style.height = (scaleY * 100) + '%';
			previewImg.style.left = (-(box.x / box.side) * 100) + '%';
			previewImg.style.top = (-(box.y / box.side) * 100) + '%';

			if (zoomValueEl) {
				zoomValueEl.textContent = state.zoom.toFixed(1) + 'x';
			}
			syncCropValues();
		}

		function updateFromPointer(clientX, clientY) {
			if (!stage) {
				return;
			}
			var rect = stage.getBoundingClientRect();
			if (!rect.width || !rect.height) {
				return;
			}
			state.x = clamp((clientX - rect.left) / rect.width, 0, 1);
			state.y = clamp((clientY - rect.top) / rect.height, 0, 1);
			renderGeometry();
		}

		function buildUi(url) {
			while (mount.firstChild) {
				mount.removeChild(mount.firstChild);
			}

			var heading = document.createElement('p');
			heading.className = 'zmai-crop-heading';
			heading.textContent = LABELS.heading;

			var help = document.createElement('p');
			help.className = 'description zmai-crop-instructions';
			help.textContent = LABELS.instructions;

			var layout = document.createElement('div');
			layout.className = 'zmai-crop-layout';

			stage = document.createElement('div');
			stage.className = 'zmai-crop-stage';
			stage.setAttribute('tabindex', '0');
			stage.setAttribute('role', 'application');
			stage.setAttribute('aria-label', LABELS.instructions);

			sourceImg = document.createElement('img');
			sourceImg.className = 'zmai-crop-source';
			sourceImg.alt = '';
			sourceImg.draggable = false;

			frameEl = document.createElement('div');
			frameEl.className = 'zmai-crop-frame';
			frameEl.setAttribute('aria-hidden', 'true');

			var reticle = document.createElement('span');
			reticle.className = 'zmai-crop-reticle';
			frameEl.appendChild(reticle);

			stage.appendChild(sourceImg);
			stage.appendChild(frameEl);

			var side = document.createElement('div');
			side.className = 'zmai-crop-side';

			var previewLabel = document.createElement('span');
			previewLabel.className = 'zmai-crop-preview-label';
			previewLabel.textContent = LABELS.previewLabel;

			var previewBox = document.createElement('div');
			previewBox.className = 'zmai-crop-thumb';
			previewImg = document.createElement('img');
			previewImg.className = 'zmai-crop-thumb-img';
			previewImg.alt = LABELS.previewLabel;
			previewImg.draggable = false;
			previewBox.appendChild(previewImg);

			var controls = document.createElement('div');
			controls.className = 'zmai-crop-controls';

			var zoomLabelEl = document.createElement('label');
			zoomLabelEl.className = 'zmai-crop-zoom-label';
			var zoomText = document.createElement('span');
			zoomText.textContent = LABELS.zoomLabel + ' ';
			zoomValueEl = document.createElement('span');
			zoomValueEl.textContent = '1.0x';
			zoomInput = document.createElement('input');
			zoomInput.type = 'range';
			zoomInput.min = '1';
			zoomInput.max = '3';
			zoomInput.step = '0.1';
			zoomInput.value = '1';
			zoomLabelEl.appendChild(zoomText);
			zoomLabelEl.appendChild(zoomValueEl);
			zoomLabelEl.appendChild(zoomInput);

			var resetBtn = document.createElement('button');
			resetBtn.type = 'button';
			resetBtn.className = 'button button-secondary zmai-crop-reset';
			resetBtn.textContent = LABELS.resetLabel;

			controls.appendChild(zoomLabelEl);
			controls.appendChild(resetBtn);

			side.appendChild(previewLabel);
			side.appendChild(previewBox);
			side.appendChild(controls);

			layout.appendChild(stage);
			layout.appendChild(side);

			mount.appendChild(heading);
			mount.appendChild(help);
			mount.appendChild(layout);

			sourceImg.addEventListener('load', function () {
				state.naturalWidth = sourceImg.naturalWidth || 0;
				state.naturalHeight = sourceImg.naturalHeight || 0;
				if (!state.naturalWidth || !state.naturalHeight) {
					resetUi();
					return;
				}
				mount.hidden = false;
				renderGeometry();
			});

			sourceImg.addEventListener('error', function () {
				// Never block native submission so server-side validation handles non-image files.
				resetUi();
			});

			stage.addEventListener('pointerdown', function (event) {
				state.dragging = true;
				if (stage.setPointerCapture) {
					try {
						stage.setPointerCapture(event.pointerId);
					} catch (e) {
						// Ignore unsupported pointer capture.
					}
				}
				updateFromPointer(event.clientX, event.clientY);
			});

			stage.addEventListener('pointermove', function (event) {
				if (!state.dragging) {
					return;
				}
				updateFromPointer(event.clientX, event.clientY);
			});

			stage.addEventListener('pointerup', function () {
				state.dragging = false;
			});

			stage.addEventListener('pointercancel', function () {
				state.dragging = false;
			});

			stage.addEventListener('keydown', function (event) {
				var step = event.shiftKey ? 0.01 : 0.05;
				if (event.key === 'ArrowLeft') {
					state.x = clamp(state.x - step, 0, 1);
				} else if (event.key === 'ArrowRight') {
					state.x = clamp(state.x + step, 0, 1);
				} else if (event.key === 'ArrowUp') {
					state.y = clamp(state.y - step, 0, 1);
				} else if (event.key === 'ArrowDown') {
					state.y = clamp(state.y + step, 0, 1);
				} else {
					return;
				}
				event.preventDefault();
				renderGeometry();
			});

			zoomInput.addEventListener('input', function () {
				var parsed = parseFloat(zoomInput.value);
				state.zoom = isFinite(parsed) ? clamp(parsed, 1.0, 3.0) : 1.0;
				renderGeometry();
			});

			resetBtn.addEventListener('click', function () {
				state.x = 0.5;
				state.y = 0.5;
				state.zoom = 1.0;
				zoomInput.value = '1';
				renderGeometry();
			});

			sourceImg.src = url;
			previewImg.src = url;
		}

		fileInput.addEventListener('change', function () {
			resetUi();
			var file = fileInput.files && fileInput.files[0];
			if (!file || typeof URL === 'undefined' || typeof URL.createObjectURL !== 'function') {
				return;
			}
			var allowed = { 'image/jpeg': true, 'image/png': true, 'image/webp': true };
			if (file.type && !allowed[file.type]) {
				return;
			}
			state.objectUrl = URL.createObjectURL(file);
			buildUi(state.objectUrl);
		});

		window.addEventListener('pagehide', revokeObjectUrl);
	}

	document.addEventListener('DOMContentLoaded', function () {
		var inputs = document.querySelectorAll('input[type="file"][data-zmai-crop-input]');
		for (var i = 0; i < inputs.length; i += 1) {
			initPicker(inputs[i]);
		}
	});
})();
