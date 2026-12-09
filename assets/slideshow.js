/**
 * WebsiteBG – Schwarz-Weiß-Hintergrund-Diashow mit organisch wechselnder Unschärfe.
 */
(function () {
	'use strict';

	var cfg = window.websitebgConfig;
	if (!cfg) {
		return;
	}

	// Elemente: { type: 'image'|'video', src, poster }. Reine URL-Listen (alt) werden als Bilder behandelt.
	var items = (cfg.items || cfg.images || []).map(function (it) {
		return typeof it === 'string' ? { type: 'image', src: it } : it;
	}).filter(function (it) {
		return it && it.src;
	});
	if (!items.length) {
		return;
	}

	var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

	var duration = Math.max(1, +cfg.duration || 6) * 1000;
	var videoMax = Math.max(1, +cfg.videoMax || 30) * 1000;
	var fade = Math.max(0, +cfg.fade || 0) * 1000;
	var blurMin = Math.max(0, +cfg.blurMin || 0);
	var blurMax = Math.max(blurMin, +cfg.blurMax || 0);
	var blurSpeed = Math.max(0.01, +cfg.blurSpeed || 1);

	function shuffle(arr) {
		for (var i = arr.length - 1; i > 0; i--) {
			var j = Math.floor(Math.random() * (i + 1));
			var t = arr[i];
			arr[i] = arr[j];
			arr[j] = t;
		}
		return arr;
	}

	if (cfg.shuffle) {
		shuffle(items);
	}

	function el(cls) {
		var d = document.createElement('div');
		d.className = cls;
		return d;
	}

	/* ---------- DOM aufbauen ---------- */

	var root = el('websitebg');
	root.setAttribute('aria-hidden', 'true');
	var stage = el('websitebg__stage');
	var layers = [el('websitebg__layer'), el('websitebg__layer')];
	stage.appendChild(layers[0]);
	stage.appendChild(layers[1]);
	root.appendChild(stage);

	if (cfg.overlayOpacity > 0) {
		var overlay = el('websitebg__overlay');
		overlay.style.backgroundColor = cfg.overlayColor || '#fff';
		overlay.style.opacity = Math.min(1, cfg.overlayOpacity);
		root.appendChild(overlay);
	}

	// Rand so wählen, dass auch bei maximaler Unschärfe keine Kanten sichtbar werden.
	root.style.setProperty('--websitebg-bleed', Math.ceil(blurMax * 3 + 10) + 'px');
	root.style.setProperty('--websitebg-fade', fade / 1000 + 's');

	document.body.insertBefore(root, document.body.firstChild);

	/* ---------- Organische Unschärfe ---------- */

	// Glattes 1D-Rauschen: zufällige Stützwerte, verbunden per Catmull-Rom-Spline.
	// Ergibt eine fließende, nicht periodische Kurve ohne „Stop-and-Go“.
	function makeNoise() {
		var n = 256;
		var v = new Array(n);
		for (var i = 0; i < n; i++) {
			v[i] = Math.random();
		}
		return function (x) {
			var i1 = Math.floor(x);
			var t = x - i1;
			var p0 = v[(i1 - 1) & 255];
			var p1 = v[i1 & 255];
			var p2 = v[(i1 + 1) & 255];
			var p3 = v[(i1 + 2) & 255];
			var t2 = t * t;
			var t3 = t2 * t;
			return 0.5 * (2 * p1 + (-p0 + p2) * t + (2 * p0 - 5 * p1 + 4 * p2 - p3) * t2 + (-p0 + 3 * p1 - 3 * p2 + p3) * t3);
		};
	}

	var noiseA = makeNoise();
	var noiseB = makeNoise();
	var offset = Math.random() * 100;

	function blurAt(seconds) {
		var t = seconds * blurSpeed + offset;
		// Langsame Grundwelle + feinere, schnellere Bewegung.
		var n = 0.75 * noiseA(t * 0.12) + 0.25 * noiseB(t * 0.37);
		n = Math.min(1, Math.max(0, n));
		// Etwas weichere Verteilung zu den Extremen hin.
		n = n * n * (3 - 2 * n);
		return blurMin + (blurMax - blurMin) * n;
	}

	var lastBlur = -1;
	function setBlur(px) {
		if (Math.abs(px - lastBlur) < 0.05) {
			return;
		}
		lastBlur = px;
		stage.style.setProperty('--websitebg-blur', px.toFixed(2) + 'px');
	}

	if (reduceMotion || blurMax - blurMin < 0.05) {
		setBlur((blurMin + blurMax) / 2);
	} else {
		var start = null;
		var tick = function (now) {
			if (start === null) {
				start = now;
			}
			setBlur(blurAt((now - start) / 1000));
			window.requestAnimationFrame(tick);
		};
		setBlur(blurAt(0));
		window.requestAnimationFrame(tick);
	}

	/* ---------- Diashow ---------- */

	var imageCache = {};
	function loadImage(url) {
		if (!imageCache[url]) {
			imageCache[url] = new Promise(function (resolve) {
				var img = new Image();
				var done = function () {
					resolve();
				};
				img.onload = function () {
					if (img.decode) {
						img.decode().then(done, done);
					} else {
						done();
					}
				};
				img.onerror = done;
				img.src = url;
			});
		}
		return imageCache[url];
	}

	// Jedes Video bekommt pro Einsatz ein eigenes <video>-Element,
	// damit es sich nie mit dem gerade ausgeblendeten Exemplar in die Quere kommt.
	function loadVideo(item) {
		return new Promise(function (resolve) {
			var v = document.createElement('video');
			v.muted = true;
			v.defaultMuted = true;
			v.playsInline = true;
			v.setAttribute('muted', '');
			v.setAttribute('playsinline', '');
			v.setAttribute('webkit-playsinline', '');
			v.setAttribute('disablepictureinpicture', '');
			v.setAttribute('aria-hidden', 'true');
			v.preload = 'auto';
			if (item.poster) {
				v.poster = item.poster;
			}

			var settled = false;
			var finish = function (ok) {
				if (settled) {
					return;
				}
				settled = true;
				window.clearTimeout(timer);
				resolve({ item: item, video: v, ok: ok });
			};
			var timer = window.setTimeout(function () {
				finish(v.readyState >= 2);
			}, 15000);

			v.addEventListener('loadeddata', function () {
				finish(true);
			});

			// Quellen der Reihe nach probieren (MP4/WebM vor dem .mov-Original).
			var sources = item.sources && item.sources.length ? item.sources : [{ src: item.src, type: '' }];
			var next = 0;
			var tryNext = function () {
				if (next >= sources.length) {
					finish(false);
					return;
				}
				var s = sources[next++];
				// Was der Browser sicher nicht kann, gar nicht erst laden. Ein leeres
				// canPlayType bei QuickTime heißt aber nicht "nein": Chrome spielt .mov oft trotzdem.
				if (s.type && s.type !== 'video/quicktime' && v.canPlayType(s.type) === '') {
					tryNext();
					return;
				}
				v.src = s.src;
				v.load();
			};
			v.addEventListener('error', tryNext);
			tryNext();
		});
	}

	// Ein Video, das sich nicht abspielen lässt und kein Standbild hat, würde nur eine leere Fläche zeigen.
	function isDead(slide) {
		return !!(slide && slide.video && !slide.ok && !slide.item.poster);
	}

	function prepare(item) {
		if (item.dead) {
			return Promise.resolve({ item: item, video: null, ok: false, dead: true });
		}
		if (item.type === 'video') {
			return loadVideo(item);
		}
		return loadImage(item.src).then(function () {
			return { item: item };
		});
	}

	function cssUrl(url) {
		return 'url("' + String(url).replace(/["\\\n\r]/g, '\\$&') + '")';
	}

	function releaseVideo(layer) {
		var v = layer.querySelector('video');
		if (v) {
			v.pause();
			v.removeAttribute('src');
			v.load();
			layer.removeChild(v);
		}
	}

	var current = 0;
	var active = 0;
	var pending = null; // { index, promise }

	function show(slide) {
		var incoming = layers[1 - active];
		var outgoing = layers[active];

		releaseVideo(incoming);
		incoming.style.backgroundImage = '';

		if (slide.video) {
			if (slide.item.poster) {
				incoming.style.backgroundImage = cssUrl(slide.item.poster);
			}
			incoming.appendChild(slide.video);
			slide.playing = false;
			if (!reduceMotion && slide.ok) {
				try {
					slide.video.currentTime = 0;
				} catch (e) {}
				var p = slide.video.play();
				slide.playing = true;
				if (p && p.catch) {
					slide.playPromise = p.catch(function () {
						slide.playing = false; // Autoplay blockiert (z. B. Stromsparmodus) → wie ein Standbild behandeln.
					});
				}
			}
		} else {
			incoming.style.backgroundImage = cssUrl(slide.item.src);
		}

		incoming.classList.add('is-front');
		outgoing.classList.remove('is-front');
		void incoming.offsetWidth; // Reflow erzwingen, damit die Transition startet.
		incoming.classList.add('is-visible');

		// Das alte Element erst ausblenden, wenn das neue komplett deckend darüberliegt,
		// so bleibt die Überblendung gleichmäßig hell, ohne „Loch“ in der Mitte.
		window.setTimeout(function () {
			if (!outgoing.classList.contains('is-front')) {
				outgoing.classList.remove('is-visible');
				releaseVideo(outgoing);
			}
		}, fade + 50);

		active = 1 - active;
	}

	// Wartet, bis das aktuelle Element weichen soll, und ruft dann cb auf.
	function hold(slide, cb) {
		var called = false;
		var go = function () {
			if (!called) {
				called = true;
				cb();
			}
		};

		if (!slide.video) {
			window.setTimeout(go, fade + duration);
			return;
		}

		var v = slide.video;
		var safety = null;

		var waitAsStill = function () {
			window.clearTimeout(safety);
			window.setTimeout(go, fade + duration);
		};

		if (!slide.playing) {
			waitAsStill();
			return;
		}
		if (slide.playPromise) {
			slide.playPromise.then(function () {
				if (!slide.playing && !called) {
					v.removeEventListener('timeupdate', check);
					v.removeEventListener('ended', go);
					waitAsStill();
				}
			});
		}

		// Spätestens nach videoMax (bzw. am Videoende) muss die Überblendung abgeschlossen sein,
		// daher beginnt sie „fade“ Sekunden vorher.
		var limit = function () {
			var len = isFinite(v.duration) && v.duration > 0 ? v.duration * 1000 : videoMax;
			return Math.max(1000, Math.min(len, videoMax) - fade);
		};
		var check = function () {
			if (v.currentTime * 1000 >= limit()) {
				v.removeEventListener('timeupdate', check);
				go();
			}
		};
		v.addEventListener('timeupdate', check);
		v.addEventListener('ended', go);

		// Absicherung, falls das Video hängt (Puffern, Tab im Hintergrund …).
		safety = window.setTimeout(go, videoMax + 5000);
	}

	function nextIndex(i) {
		return (i + 1) % items.length;
	}

	function prepareIndex(i) {
		pending = { index: i, promise: prepare(items[i]) };
	}

	function advance() {
		var idx = nextIndex(current);

		if (idx === 0 && cfg.shuffle && items.length > 2) {
			var last = items[current];
			shuffle(items);
			if (items[0] === last) {
				items.push(items.shift());
			}
			pending = null; // Reihenfolge hat sich geändert.
		}

		var promise = pending && pending.index === idx ? pending.promise : prepare(items[idx]);
		pending = null;

		promise.then(function (slide) {
			current = idx;
			showOrSkip(slide);
		});
	}

	// Nicht abspielbare Elemente merken und überspringen. Sind alle tot, bleibt die dunkle Grundfläche.
	var deadInRow = 0;
	function showOrSkip(slide) {
		if (slide.dead || isDead(slide)) {
			slide.item.dead = true;
			deadInRow++;
			if (deadInRow < items.length) {
				advance();
			}
			return;
		}
		deadInRow = 0;
		run(slide);
	}

	function run(slide) {
		show(slide);
		// Bei nur einem Bild gibt es nichts zu wechseln; ein einzelnes Video wird in sich selbst übergeblendet.
		if (items.length > 1 || slide.video) {
			prepareIndex(nextIndex(current));
			hold(slide, advance);
		}
	}

	prepare(items[0]).then(showOrSkip);
})();
