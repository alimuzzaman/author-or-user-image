(function () {
	'use strict';

	var LABELS = window.zmaiCropPicker || {
		heading: 'Adjust square crop',
		instructions: 'Click, drag, or use arrow keys to choose the focal point.',
		zoomLabel: 'Zoom',
		resetLabel: 'Reset to center',
		previewLabel: 'Square preview'
	};

	var LIMITS = {
		maxDimension: Number(LABELS.maxDimension) || 0,
		maxBytes: Number(LABELS.maxBytes) || 0
	};
	// Longest side of the smaller copy, tried in order until one fits the byte limit.
	var SHRINK_SIDES = [2048, 1024];

	/**
	 * Sizes to try for a photo the server would refuse. Empty when the photo is within the limits.
	 */
	function shrinkPlan(width, height, bytes, limits) {
		var plan = [];
		if (!(width >= 1) || !(height >= 1) || !limits) {
			return plan;
		}
		var tooWide = limits.maxDimension > 0 && (width > limits.maxDimension || height > limits.maxDimension);
		var tooHeavy = limits.maxBytes > 0 && bytes > limits.maxBytes;
		if (!tooWide && !tooHeavy) {
			return plan;
		}
		for (var i = 0; i < SHRINK_SIDES.length; i += 1) {
			var scale = Math.min(1, SHRINK_SIDES[i] / Math.max(width, height));
			var size = {
				width: Math.max(1, Math.round(width * scale)),
				height: Math.max(1, Math.round(height * scale))
			};
			var last = plan[plan.length - 1];
			if (!last || last.width !== size.width || last.height !== size.height) {
				plan.push(size);
			}
		}
		return plan;
	}

	/**
	 * Whether the first bytes of a file show, beyond doubt, an image with a single frame.
	 *
	 * A canvas keeps only one frame, so a shrunk animation would reach the server as a still
	 * image and be accepted, although the server refuses animations. Only a file that is known
	 * to be still is shrunk; anything animated or unclear is left for the server to judge.
	 *
	 * PNG: an "acTL" chunk before the first "IDAT" chunk marks an animation. WebP: the first
	 * chunk is "VP8 " or "VP8L" for a simple still image, or "VP8X" with an animation flag.
	 */
	function knownStill(bytes, type) {
		function tag(offset) {
			return String.fromCharCode(bytes[offset], bytes[offset + 1], bytes[offset + 2], bytes[offset + 3]);
		}
		if (type === 'image/jpeg') {
			return true;
		}
		if (type === 'image/png') {
			var offset = 8;
			while (offset + 8 <= bytes.length) {
				var length = ((bytes[offset] << 24) | (bytes[offset + 1] << 16) | (bytes[offset + 2] << 8) | bytes[offset + 3]) >>> 0;
				var chunk = tag(offset + 4);
				if (chunk === 'IDAT') {
					return true;
				}
				if (chunk === 'acTL' || chunk === 'IEND') {
					return false;
				}
				offset += 12 + length;
			}
			return false;
		}
		if (type === 'image/webp') {
			if (bytes.length < 21 || tag(0) !== 'RIFF' || tag(8) !== 'WEBP') {
				return false;
			}
			var first = tag(12);
			if (first === 'VP8 ' || first === 'VP8L') {
				return true;
			}
			// Bit 1 of the VP8X flags byte is the animation flag.
			return first === 'VP8X' && (bytes[20] & 2) === 0;
		}
		return false;
	}

	/**
	 * Replace the chosen file with a smaller copy drawn from the decoded image. The copy keeps the
	 * file name, type and proportions, so the crop fractions stay valid. Any failure leaves the
	 * original in place for the server to judge. finished() is called once, when no more work is
	 * pending, whatever the outcome.
	 */
	function shrinkSelection(fileInput, file, image, done, finished) {
		var ended = false;
		function end() {
			if (!ended) {
				ended = true;
				finished();
			}
		}
		var plan = shrinkPlan(image.naturalWidth, image.naturalHeight, file.size, LIMITS);
		if (!plan.length || typeof File !== 'function' || typeof DataTransfer !== 'function') {
			end();
			return;
		}
		var canvas = document.createElement('canvas');
		if (!canvas.getContext || !canvas.toBlob) {
			end();
			return;
		}
		function attempt(index) {
			if (index >= plan.length || !fileInput.files || fileInput.files[0] !== file) {
				end();
				return;
			}
			var size = plan[index];
			try {
				canvas.width = size.width;
				canvas.height = size.height;
				var context = canvas.getContext('2d');
				if (!context) {
					end();
					return;
				}
				context.drawImage(image, 0, 0, size.width, size.height);
				canvas.toBlob(function (blob) {
					if (!blob || blob.type !== file.type || blob.size < 1) {
						end();
						return;
					}
					if (LIMITS.maxBytes > 0 && blob.size > LIMITS.maxBytes) {
						attempt(index + 1);
						return;
					}
					if (!fileInput.files || fileInput.files[0] !== file) {
						end();
						return;
					}
					try {
						var transfer = new DataTransfer();
						transfer.items.add(new File([blob], file.name, { type: file.type, lastModified: file.lastModified }));
						fileInput.files = transfer.files;
					} catch (e) {
						end();
						return;
					}
					if (fileInput.files && fileInput.files[0] && fileInput.files[0] !== file) {
						done(size);
					}
					end();
				}, file.type, 0.9);
			} catch (e) {
				// A canvas that cannot be drawn or read leaves the original file in place.
				end();
			}
		}
		if (file.type === 'image/jpeg') {
			attempt(0);
			return;
		}
		if (typeof file.slice !== 'function' || typeof FileReader !== 'function') {
			end();
			return;
		}
		// What tells a still image from an animation sits before the image data; one megabyte
		// covers any sane header.
		var reader = new FileReader();
		reader.onload = function () {
			var still = false;
			try {
				still = knownStill(new Uint8Array(reader.result), file.type);
			} catch (e) {
				still = false;
			}
			if (!still) {
				end();
				return;
			}
			attempt(0);
		};
		reader.onerror = end;
		reader.readAsArrayBuffer(file.slice(0, 1048576));
	}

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
			dragging: false,
			pending: null
		};

		// While a chosen photo is still being decoded or shrunk, a submit is held back and sent
		// again once the work has ended. Otherwise a quick click would upload the oversized
		// original, which the server refuses.
		var form = fileInput.form;
		var heldSubmit = null;

		function endPending(token) {
			if (state.pending !== token) {
				return;
			}
			state.pending = null;
			if (!heldSubmit || !form) {
				return;
			}
			var submitter = heldSubmit;
			heldSubmit = null;
			if (typeof form.requestSubmit === 'function') {
				if (submitter === true) {
					form.requestSubmit();
				} else {
					form.requestSubmit(submitter);
				}
			} else if (submitter !== true && typeof submitter.click === 'function') {
				submitter.click();
			} else {
				form.submit();
			}
		}

		if (form) {
			form.addEventListener('submit', function (event) {
				if (!state.pending) {
					return;
				}
				event.preventDefault();
				event.stopImmediatePropagation();
				heldSubmit = event.submitter || true;
			}, true);
		}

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

		function buildUi(url, file, token) {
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
				if (state.selection !== token) {
					// Another file was chosen in the meantime; this picture is no longer shown.
					return;
				}
				state.naturalWidth = sourceImg.naturalWidth || 0;
				state.naturalHeight = sourceImg.naturalHeight || 0;
				if (!state.naturalWidth || !state.naturalHeight) {
					resetUi();
					endPending(token);
					return;
				}
				mount.hidden = false;
				renderGeometry();
				shrinkSelection(fileInput, file, sourceImg, function (size) {
					if (!LABELS.resizedNotice || !sourceImg) {
						return;
					}
					var note = document.createElement('p');
					note.className = 'description zmai-crop-resized';
					note.setAttribute('role', 'status');
					note.textContent = String(LABELS.resizedNotice).replace('%1$s', size.width).replace('%2$s', size.height);
					mount.appendChild(note);
				}, function () {
					endPending(token);
				});
			});

			sourceImg.addEventListener('error', function () {
				if (state.selection !== token) {
					return;
				}
				// Never block native submission so server-side validation handles non-image files.
				resetUi();
				endPending(token);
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
			state.selection = null;
			// A submit that waited for the earlier photo is dropped: the user chose again and
			// must be able to look at the new photo before it is sent.
			heldSubmit = null;
			var file = fileInput.files && fileInput.files[0];
			var allowed = { 'image/jpeg': true, 'image/png': true, 'image/webp': true };
			if (!file || typeof URL === 'undefined' || typeof URL.createObjectURL !== 'function' || (file.type && !allowed[file.type])) {
				// Nothing to prepare, so nothing holds the form any longer.
				state.pending = null;
				return;
			}
			state.objectUrl = URL.createObjectURL(file);
			var token = {};
			state.selection = token;
			state.pending = token;
			// A decode that never reports back must not hold the form for good.
			window.setTimeout(function () {
				endPending(token);
			}, 15000);
			buildUi(state.objectUrl, file, token);
		});

		window.addEventListener('pagehide', revokeObjectUrl);
	}

	document.addEventListener('DOMContentLoaded', function () {
		var inputs = document.querySelectorAll('input[type="file"][data-zmai-crop-input]');
		for (var i = 0; i < inputs.length; i += 1) {
			initPicker(inputs[i]);
		}
	});

	if (typeof module !== 'undefined' && module.exports) {
		module.exports = { shrinkPlan: shrinkPlan, knownStill: knownStill };
	}
})();
