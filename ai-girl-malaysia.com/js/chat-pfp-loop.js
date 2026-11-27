/* Profile 头图（#pfp-carousel）：第 1 张静态人设图，第 2 张动态图，可来回切。
   实现要点：不新增 .carousel-item（会破坏 chat.js 的轮播布局），而是把 <video> 作为
   覆盖层放进同一个 item 里，用两个圆点切换「图 / 动图」两种模式。
   - 进页先正常显示静态人设图，约 520ms 后自动加载并淡入动图（每个角色只自动一次；
   prefers-reduced-motion 时跳过）；
   - 点第 1 个点（人设图）：暂停并回到静态图，本角色内不再自动切回动图；
   - 点第 2 个点（动图）：赋 src 并播放；
   - 左右箭头常显（CSS !important + 类/内联样式清理，400ms 守护一次），点击在「图 / 动图」间来回切。
   接口：GET /api/live/personaProfile?role_key=<id> -> { data: { name, cover, loop_url } } */
(function () {
	'use strict';

	var API_BASE = '/api/live';
	/* 2026-11-27：避开 Bunny 上被缓存的限流错误 JSON（限流响应原先没有 Cache-Control，
	   被当静态对象缓存 30 天）。服务端已改为 no-store，前端加固定构建串换缓存键。 */
	var CACHE_BUST = '20261127b';
	var VIDEO_CLASS = 'fy-pfp-loop';
	var MODE_CLASS = 'fy-mode-video';
	var STYLE_ID = 'fyPfpLoopCss';

	var coverUrl = '';
	var loopUrl = '';
	var roleKey = '';
	var scheduled = 0;
	var observing = false;
	var mode = 'photo';
	/* A. 动图自动播放的每角色一次性闸门 */
	var autoRole = '';        /* 已触发过自动播放的 roleKey */
	var autoTried = false;    /* 本角色是否已尝试自动播放 */
	var manualPhoto = false;  /* 用户手动点过「人设图」：本角色内不再自动切回动图 */
	var autoTimer = 0;

	/* B. 左右箭头不能被 chat.js / chat-gift 的类切换弄消失 */
	var ARROW_SEL = '#pfp-carousel #prevBtn, #pfp-carousel #nextBtn';
	var ARROW_CLASSES = ['hidden', 'invisible', 'opacity-0', 'pointer-events-none'];

	/* C. 裸未签名 /storage/ 地址：素材已迁独立存储，主站 nginx 对整个 /storage/ location 直接
	   return 403。这种前缀的 loop 一定播不出来，当成「没有动图」处理，别白等一次必然失败的请求。 */
	function bareStorageUrl(u) {
		if (!u) return false;
		var s = String(u);
		return /^\/(?:public\/)?storage\//.test(s) ||
			/^https?:\/\/[^/]+\/(?:public\/)?storage\//.test(s);
	}

	/* ---------- role_key：地址栏 ?id= 优先，回退消息列表里选中的角色 ---------- */
	function urlRoleKey() {
		var m = /[?&]id=([^&#]*)/.exec(window.location.search || '');
		if (!m) return '';
		var v = m[1].replace(/\+/g, ' ');
		try { v = decodeURIComponent(v) } catch (e) {}
		return v;
	}

	function activeRoleKey() {
		var a = document.querySelector('#message-list a.chat-obj.active, #message-list a.chat-obj[data-active="1"]');
		if (!a) a = document.querySelector('#message-list a.chat-obj');
		return a ? (a.getAttribute('data-id') || '') : '';
	}

	function currentRoleKey() {
		var k = urlRoleKey();
		if (k) return k;
		return activeRoleKey();
	}

	/* ---------- DOM ---------- */
	function carousel() {
		return document.querySelector('#pfp-carousel .carousel');
	}

	function firstItem() {
		var c = carousel();
		return c ? c.querySelector('.carousel-item') : null;
	}

	function dots() {
		var box = document.querySelector('#pfp-carousel .carousel-dots');
		return box ? box.querySelectorAll('.dot') : [];
	}

	/* ---------- 样式：动图只是覆盖层 ---------- */
	function ensureCss() {
		if (document.getElementById(STYLE_ID)) return;
		var s = document.createElement('style');
		s.id = STYLE_ID;
		s.textContent =
			'#pfp-carousel .carousel-item{position:relative}' +
			'#pfp-carousel .carousel-item>.' + VIDEO_CLASS + '{position:absolute;inset:0;width:100%;height:100%;' +
			'object-fit:cover;object-position:center;opacity:0;transition:opacity .18s ease;pointer-events:none;z-index:2}' +
			'#pfp-carousel .carousel-item.' + MODE_CLASS + '>.' + VIDEO_CLASS + '.is-on{opacity:1}' +
			/* 右栏大图区的箭头：任何外部类/内联样式都不许把它们藏起来；
			   z-index:20 是给动图覆盖层（z-index:2）让路——kiss 等站的构建里
			   视频层压在箭头上方，看起来就像「播了动图按钮就没了」。 */
			'#pfp-carousel #prevBtn,#pfp-carousel #nextBtn{display:block!important;visibility:visible!important;opacity:1!important;pointer-events:auto!important;z-index:20!important}';
		(document.head || document.documentElement).appendChild(s);
	}

	/* ---------- 视频覆盖层 ---------- */
	function ensureVideo() {
		var item = firstItem();
		if (!item) return null;
		var v = item.querySelector('.' + VIDEO_CLASS);
		if (v) return v;
		v = document.createElement('video');
		v.className = VIDEO_CLASS;
		v.muted = true;
		v.defaultMuted = true;
		v.loop = true;
		v.setAttribute('muted', '');
		v.setAttribute('loop', '');
		v.setAttribute('playsinline', '');
		v.setAttribute('webkit-playsinline', '');
		v.setAttribute('preload', 'none');
		v.setAttribute('aria-hidden', 'true');
		if (loopUrl) v.setAttribute('data-src', loopUrl);
		v.addEventListener('canplay', function () {
			if (mode === 'video') v.classList.add('is-on');
		});
		v.addEventListener('error', function () {
			v.classList.remove('is-on');
		});
		item.appendChild(v);
		return v;
	}

	function reducedMotion() {
		try {
			return !!(window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches);
		} catch (e) { return false; }
	}

	function itemCount() {
		var c = carousel();
		return c ? c.querySelectorAll('.carousel-item').length : 0;
	}

	/* B. 箭头守护：去掉 Tailwind 的 hidden/invisible/opacity-0/pointer-events-none 和内联隐藏 */
	function guardArrows() {
		var list = document.querySelectorAll(ARROW_SEL);
		for (var i = 0; i < list.length; i++) {
			var el = list[i];
			for (var j = 0; j < ARROW_CLASSES.length; j++) {
				if (el.classList.contains(ARROW_CLASSES[j])) el.classList.remove(ARROW_CLASSES[j]);
			}
			if (el.hasAttribute('hidden')) el.removeAttribute('hidden');
			if (el.style.display === 'none') el.style.display = '';
			if (el.style.visibility === 'hidden') el.style.visibility = '';
			if (el.style.opacity === '0') el.style.opacity = '';
			if (el.style.pointerEvents === 'none') el.style.pointerEvents = '';
		}
	}

	function playVideo() {
		var v = ensureVideo();
		var item = firstItem();
		if (!v || !item) return;
		var src = v.getAttribute('data-src') || loopUrl;
		/* 裸 /storage/ 必然 403：不设 src、不 load，也不进动图模式 */
		if (!src || bareStorageUrl(src)) return;
		if (v.getAttribute('src') !== src) {
			v.setAttribute('src', src);
			try { v.load() } catch (e) {}   /* preload=none 时必须显式 load，否则永不发起请求 */
		}
		v.muted = true;
		v.preload = 'auto';
		item.classList.add(MODE_CLASS);
		var p = v.play();
		if (p && p.catch) p.catch(function () {});
		if (v.readyState >= 3) v.classList.add('is-on');
		/* 公网/签名 URL 首包慢，readyState 一次不够：等真正播起来再显示 */
		if (!v.getAttribute('data-bound')) {
			v.setAttribute('data-bound', '1');
			var show = function () { v.classList.add('is-on'); };
			v.addEventListener('loadeddata', show);
			v.addEventListener('playing', show);
			v.addEventListener('canplay', show);
			var tries = 0;
			var timer = setInterval(function () {
				tries++;
				if (v.readyState >= 2 || tries > 40) {
					clearInterval(timer);
					if (v.readyState >= 2) show();
				}
			}, 250);
		}
	}

	/* A. 动图自动播放：静态人设图先正常显示，再延迟把 loop 挂上并淡入（每角色一次）
	   —— playVideo() 已包含 preload=auto / src / load() / muted / play() / is-on 全套逻辑 */
	function autoPlayLoop() {
		if (!loopUrl || manualPhoto) return;
		if (reducedMotion()) return;
		if (autoRole !== roleKey) { autoRole = roleKey; autoTried = false; }
		if (autoTried) return;
		autoTried = true;
		if (autoTimer) window.clearTimeout(autoTimer);
		autoTimer = window.setTimeout(function () {
			autoTimer = 0;
			/* 延迟窗口内可能切了角色（loopUrl 已重置）或用户手动点了「人设图」 */
			if (!loopUrl || manualPhoto) return;
			mode = 'video';
			paintDots();
			playVideo();
		}, 520);
	}

	function stopVideo(drop) {
		var v = firstItem() ? firstItem().querySelector('.' + VIDEO_CLASS) : null;
		var item = firstItem();
		if (item) item.classList.remove(MODE_CLASS);
		if (!v) return;
		try { v.pause() } catch (e) {}
		v.classList.remove('is-on');
		if (drop && v.getAttribute('src')) {
			v.removeAttribute('src');
			try { v.load() } catch (e) {}
		}
	}

	function setMode(next) {
		if (next === 'video') {
			if (!loopUrl) return;
			mode = 'video';
			manualPhoto = false;   /* 用户主动要动图：恢复本角色的自动/手动切换 */
		} else {
			mode = 'photo';
			manualPhoto = true;    /* 用户主动回到人设图：本角色内不再自动切回动图 */
		}
		paintDots();
		if (mode === 'video') playVideo();
		else stopVideo(true);
	}

	function paintDots() {
		/* 礼物 item 在场（>2 项）时点由 chat-gift 自己维护，别去染指 */
		if (itemCount() > 2) return;
		var ds = dots();
		for (var i = 0; i < ds.length; i++) {
			if (i === 0) ds[i].classList.toggle('active', mode === 'photo');
			else ds[i].classList.toggle('active', mode === 'video');
		}
	}

	/* 只留 2 个圆点：一个图、一个动图；chat-gift 追加礼物 item 后交还给它 */
	function ensureDots() {
		if (itemCount() > 2) return;
		var box = document.querySelector('#pfp-carousel .carousel-dots');
		if (!box) return;
		var ds = box.querySelectorAll('.dot');
		var i;
		for (i = 2; i < ds.length; i++) box.removeChild(ds[i]);
		while (box.querySelectorAll('.dot').length < 2) {
			var d0 = box.querySelector('.dot');
			var d = d0 ? d0.cloneNode(false) : document.createElement('button');
			d.className = (d0 ? d0.className : 'dot').replace('active', '').replace(/\s+/g, ' ').trim();
			d.setAttribute('data-index', String(box.querySelectorAll('.dot').length));
			box.appendChild(d);
		}
		var list = box.querySelectorAll('.dot');
		list[0].setAttribute('data-index', '0');
		list[1].setAttribute('data-index', '1');
		list[0].setAttribute('title', 'Photo');
		list[1].setAttribute('title', 'Motion');
	}

	function sync() {
		if (!carousel()) return;
		ensureCss();
		guardArrows();
		if (coverUrl) {
			var img = firstItem() ? firstItem().querySelector('img') : null;
			if (img && img.getAttribute('src') !== coverUrl) img.setAttribute('src', coverUrl);
		}
		ensureDots();
		if (loopUrl) {
			var v = ensureVideo();
			if (v && !v.getAttribute('data-src')) v.setAttribute('data-src', loopUrl);
		}
		/* A4：chat.js 的 $('.carousel').html(html) 会把 video 层整个冲掉。补回的 video
		   是从零创建的（preload=none、src 为空、opacity:0）；只要本角色已自动播过且用户没
		   手动选人设图，下面的 playVideo() 会重新挂 src / load() / play()，靠 readyState 与
		   canplay|loadeddata|playing 事件补上 is-on，不会停在 opacity:0。 */
		if (mode === 'video') playVideo();
		else stopVideo(false);
		paintDots();
	}

	function schedule(delay) {
		if (scheduled) return;
		scheduled = window.setTimeout(function () {
			scheduled = 0;
			sync();
		}, delay || 0);
	}

	function watch() {
		if (observing) return;
		var root = document.getElementById('pfp-carousel');
		if (!root || !window.MutationObserver) return;
		observing = true;
		var mo = new MutationObserver(function (recs) {
			/* 任何人动了 carousel 都可能顺带把箭头藏起来：先补显 */
			guardArrows();
			/* chat.js 重绘 carousel 会把 video 层一起冲掉，需要补回 */
			for (var i = 0; i < recs.length; i++) {
				if (recs[i].type === 'childList' && recs[i].addedNodes.length) {
					schedule(0);
					return;
				}
			}
		});
		mo.observe(root, { childList: true, subtree: true });
	}

	/* ---------- 点击：捕获阶段拦下圆点，避免被 chat.js 的轮播逻辑带走 ---------- */
	function bindNav() {
		document.addEventListener('click', function (e) {
			var t = e.target;
			if (!t || !t.closest) return;
			var dot = t.closest('#pfp-carousel .carousel-dots .dot');
			var navPrev = t.closest('#pfp-carousel #prevBtn, #prevBtn');
			var navNext = t.closest('#pfp-carousel #nextBtn, #nextBtn');
			if (!dot && !navPrev && !navNext) return;
			/* 礼物 item 在场时圆点是 chat-gift 的（按 item 数重建）：整次点击放行给它，
			   连 preventDefault/stopPropagation 都不做，否则它的 dotsWrap 监听收不到事件 */
			if (dot && itemCount() > 2) return;
			e.preventDefault();
			e.stopPropagation();
			if (dot) {
				var ds = dots();
				var idx = Array.prototype.indexOf.call(ds, dot);
				if (idx < 0) idx = parseInt(dot.getAttribute('data-index'), 10) || 0;
				setMode(idx === 0 ? 'photo' : 'video');
				return;
			}
			/* 左右箭头：在「人设图 / 动图」之间来回切 */
			setMode(mode === 'video' ? 'photo' : 'video');
		}, true);
	}

	/* ---------- 数据 ---------- */
	// 前端目录 alias 只是候选：只有后端 personaProfile 返回了同名角色，才允许用目录
	// 封面/loop 补空。后端 00000 且 name 空/不一致时宁可保持静态，绝不猜成别人。
	function catalogMedia(key, d) {
		try {
			var hit = window.__homeRoleFor && window.__homeRoleFor(key);
			var name = hit && hit.role && String(hit.role.name || '').trim();
			var got = String((d && d.name) || '').trim();
			if (name && got && name === got) {
				return { cover: hit.role.cover_url || '', loop: hit.role.loop_url || '' };
			}
		} catch (e) {}
		return { cover: '', loop: '' };
	}

	function resetMedia() {
		coverUrl = '';
		loopUrl = '';
		/* 换角色：自动播放闸门与「手动选图」偏好都作废，新角色自己重新走一次 */
		autoRole = '';
		autoTried = false;
		manualPhoto = false;
		if (autoTimer) { window.clearTimeout(autoTimer); autoTimer = 0; }
		var v = firstItem() ? firstItem().querySelector('.' + VIDEO_CLASS) : null;
		if (v) {
			v.removeAttribute('data-src');
			v.classList.remove('is-on');
		}
		stopVideo(true);
	}

	function applyPayload(res) {
		var d = (res && res.data) || res || {};
		var c = catalogMedia(roleKey, d);
		coverUrl = typeof d.cover === 'string' ? d.cover : (d.cover_url || '');
		loopUrl = typeof d.loop_url === 'string' ? d.loop_url : (d.loopUrl || '');
		if (!coverUrl) coverUrl = c.cover;
		if (!loopUrl) loopUrl = c.loop;
		/* 服务端已按「对象真实存在」过滤过 loop_url；这里再兜一层，历史上缓存下来的
		   裸 /storage/ai_media/<name>/loop.mp4（未签名）在独立存储上线后必然 404/403 */
		if (loopUrl && bareStorageUrl(loopUrl)) loopUrl = '';
		if (!loopUrl) {
			if (mode === 'video') mode = 'photo';
			var v = firstItem() ? firstItem().querySelector('.' + VIDEO_CLASS) : null;
			if (v) v.removeAttribute('data-src');
		}
		schedule(0);
		/* A. 拿到 loop_url 就排队自动播：静态人设图先出，再淡入动图 */
		autoPlayLoop();
	}

	function load(key) {
		if (!key || !window.fetch) return;
		fetch(API_BASE + '/personaProfile?role_key=' + encodeURIComponent(key) + '&_v=' + CACHE_BUST, {
			credentials: 'same-origin',
			headers: { 'Accept': 'application/json' }
		}).then(function (r) {
			return r.json();
		}).then(function (res) {
			if (key !== roleKey) return;
			applyPayload(res);
		}).catch(function () {});
	}

	function boot() {
		ensureCss();
		bindNav();
		watch();
		/* B. 箭头常显：sync()/MutationObserver 之外再挂一个 400ms 的轻量守护
		   （chat.js 首屏 12 秒的 html.fy-await-name 遮罩、chat-gift 的 outerHTML 重建都在窗口内） */
		guardArrows();
		window.setInterval(guardArrows, 400);
		// 一直保留轻量键监测：用户可能在页面停留很久后再切会话，
		// 不能 21 秒后停表，否则旧角色的 loop 会一直挂在新角色上。
		(function tick() {
			var k = currentRoleKey();
			if (k && k !== roleKey) {
				roleKey = k;
				mode = 'photo';
				// 先清掉上一位角色的 cover/loop，弱网下也不会把旧动图留到新角色头上
				resetMedia();
				schedule(0);
				load(k);
			}
			sync();
			window.setTimeout(tick, 1000);
		})();
		sync();
	}

	if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', boot);
	else boot();
})();
