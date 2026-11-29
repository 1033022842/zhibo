/* Chat 页左侧历史会话列表：左滑操作区（Pin / Unpin / Delete）+ 置顶排序
 * - 触摸/鼠标按住左拖露出右侧操作区，阈值 48px，最大位移 104px（translateX）
 * - 置顶写入 localStorage['fy.pin']（JSON 数组，存会话 id 字符串）
 * - 列表重渲染后由 MutationObserver 自动重新挂载；WeakSet 防重复绑定
 * - Delete 复用原有 [data-delete-conv] 的 click，不自行弹确认框
 * - 不使用 innerHTML 拼接任何数据
 */
(function () {
  'use strict'

  var PIN_KEY = 'fy.pin'
  var ACTION_W = 104
  var THRESHOLD = 48
  var DRAG_START = 6

  var listEl = null
  var listObserver = null
  var syncTimer = 0
  var openRow = null
  var mountedRows = new WeakSet()

  var CSS = [
    '#message-list a.chat-obj.fy-conv{position:relative;overflow:hidden;touch-action:pan-y;',
    '-webkit-user-select:none;user-select:none}',
    '#message-list a.chat-obj.fy-conv .fy-conv-inner{position:relative;z-index:1;display:flex;',
    'align-items:center;gap:14px;width:100%;min-width:0;box-sizing:border-box;background:inherit;',
    'transition:transform .22s cubic-bezier(.2,.7,.3,1),padding-left .22s cubic-bezier(.2,.7,.3,1);will-change:transform}',
    '#message-list a.chat-obj.fy-conv.fy-conv-dragging .fy-conv-inner{transition:none}',
    '#message-list a.chat-obj.fy-conv{background:transparent!important;border-color:transparent!important;',
    'border-radius:12px!important;box-shadow:none;transition:background .16s ease,box-shadow .16s ease}',
    '#message-list a.chat-obj.fy-conv:hover{background:rgba(255,255,255,.05)!important}',
    '#message-list a.chat-obj.fy-conv.active{background:rgba(255,255,255,.07)!important;',
    'border-color:transparent!important;box-shadow:none;padding:9px 10px!important}',
    '#message-list a.chat-obj.fy-conv.active:before{content:"";position:absolute;left:0;top:9px;bottom:9px;',
    'width:3px;border-radius:0 3px 3px 0;background:#e75275;z-index:2}',
    '#message-list a.chat-obj.fy-conv.active .fy-conv-name{color:#fff}',
    '#message-list .fy-conv-actions{position:absolute;z-index:0;top:50%;right:12px;',
    'transform:translateY(-50%);width:92px;display:flex;align-items:center;gap:8px;',
    'opacity:0;pointer-events:none;transition:opacity .18s ease}',
    '#message-list a.chat-obj.fy-conv.fy-conv-open .fy-conv-actions,',
    '#message-list a.chat-obj.fy-conv.fy-conv-dragging .fy-conv-actions{opacity:1;pointer-events:auto}',
    '#message-list .fy-conv-actions button{flex:0 0 auto;width:42px;height:42px;padding:0;',
    'border-radius:999px;border:1px solid rgba(255,255,255,.12);background:rgba(255,255,255,.06);',
    'color:#c9c9ce;display:inline-flex;align-items:center;justify-content:center;cursor:pointer;',
    'transition:background .15s ease,color .15s ease,border-color .15s ease}',
    '#message-list .fy-conv-actions button svg{display:block;width:18px;height:18px}',
    '#message-list .fy-conv-actions button:hover{background:rgba(255,255,255,.14);color:#fff}',
    '#message-list .fy-conv-actions .fy-conv-del:hover{background:rgba(231,82,117,.18);',
    'border-color:rgba(231,82,117,.5);color:#ff7b9c}',
    '#message-list .fy-conv-actions .fy-conv-pin[aria-pressed="true"]{background:rgba(231,82,117,.16);',
    'border-color:rgba(231,82,117,.45);color:#ff8aa8}',
    '#message-list .fy-conv-actions button:focus-visible{outline:2px solid #e75275;outline-offset:2px}',
    '#message-list a.chat-obj.fy-conv-pinned .fy-conv-top{display:flex;align-items:center;gap:6px}',
    '#message-list a.chat-obj.fy-conv-pinned .fy-conv-name{flex:0 1 auto;min-width:0}',
    '#message-list .fy-conv-pin-badge{flex:0 0 auto;display:inline-flex;align-items:center;',
    'justify-content:center;width:13px;height:13px;color:#ff8aa8;margin-left:2px;opacity:.9}',
    '#message-list .fy-conv-pin-badge svg{display:block;width:13px;height:13px}',
    '#message-list a.chat-obj.fy-conv img{-webkit-user-drag:none;user-drag:none}'
  ].join('')

  function injectCss() {
    var style = document.getElementById('fyConvActionsCss')
    if (style) return
    style = document.createElement('style')
    style.id = 'fyConvActionsCss'
    style.textContent = CSS
    ;(document.head || document.documentElement).appendChild(style)
  }

  function readPins() {
    try {
      var raw = JSON.parse(localStorage.getItem(PIN_KEY) || '[]')
      if (!Array.isArray(raw)) return []
      var out = []
      for (var i = 0; i < raw.length; i++) {
        var id = String(raw[i] == null ? '' : raw[i])
        if (id !== '' && out.indexOf(id) < 0) out.push(id)
      }
      return out
    } catch (e) {
      return []
    }
  }

  function writePins(ids) {
    try { localStorage.setItem(PIN_KEY, JSON.stringify(ids)) } catch (e) {}
  }

  function pageOrderMap() {
    var map = Object.create(null)
    try {
      var list = JSON.parse(localStorage.getItem('pageList') || '[]')
      if (Array.isArray(list)) {
        for (var i = 0; i < list.length; i++) {
          var id = String((list[i] && list[i].id) == null ? '' : list[i].id)
          if (id !== '' && map[id] === undefined) map[id] = i
        }
      }
    } catch (e) {}
    return map
  }

  function makePinSvg() {
    var NS = 'http://www.w3.org/2000/svg'
    var svg = document.createElementNS(NS, 'svg')
    svg.setAttribute('viewBox', '0 0 16 16')
    svg.setAttribute('aria-hidden', 'true')
    svg.setAttribute('focusable', 'false')
    var path = document.createElementNS(NS, 'path')
    path.setAttribute('fill', 'currentColor')
    path.setAttribute(
      'd',
      'M9.828.722a.5.5 0 0 1 .354.146l4.95 4.95a.5.5 0 0 1-.354.853h-1.06l-2.83 2.83v2.83' +
      'a.5.5 0 0 1-.853.353l-2.83-2.83-4.242 4.243a.5.5 0 1 1-.708-.708l4.243-4.242-2.83-2.83' +
      'a.5.5 0 0 1 .353-.853h2.83l2.83-2.83V.722a.5.5 0 0 1 .5-.5z'
    )
    svg.appendChild(path)
    return svg
  }

  function makeTrashSvg() {
    var NS = 'http://www.w3.org/2000/svg'
    var svg = document.createElementNS(NS, 'svg')
    svg.setAttribute('viewBox', '0 0 24 24')
    svg.setAttribute('aria-hidden', 'true')
    svg.setAttribute('focusable', 'false')
    var path = document.createElementNS(NS, 'path')
    path.setAttribute('fill', 'currentColor')
    path.setAttribute(
      'd',
      'M9 3a1 1 0 0 0-1 1v1H4.5a1 1 0 1 0 0 2H5v12a2 2 0 0 0 2 2h10a2 2 0 0 0 2-2V7h.5a1 1 0 1 0 0-2H16V4a1 1 0 0 0-1-1H9zm.5 2h5v1H9.5V5zM7 7h10v12H7V7zm3 3a1 1 0 0 1 1 1v5a1 1 0 1 1-2 0v-5a1 1 0 0 1 1-1zm4 0a1 1 0 0 1 1 1v5a1 1 0 1 1-2 0v-5a1 1 0 0 1 1-1z'
    )
    svg.appendChild(path)
    return svg
  }

  function pinBadge() {
    var badge = document.createElement('span')
    badge.className = 'fy-conv-pin-badge'
    badge.setAttribute('aria-hidden', 'true')
    badge.appendChild(makePinSvg())
    return badge
  }

  function rowId(row) {
    return String((row && row.getAttribute('data-id')) || '')
  }

  function applyPinState(row) {
    if (!row) return
    var id = rowId(row)
    var pinned = id !== '' && readPins().indexOf(id) >= 0
    row.classList.toggle('fy-conv-pinned', pinned)

    var top = row.querySelector('.fy-conv-top')
    var badge = top ? top.querySelector('.fy-conv-pin-badge') : null
    if (pinned) {
      if (top && !badge) top.appendChild(pinBadge())
    } else if (badge && badge.parentNode) {
      badge.parentNode.removeChild(badge)
    }

    var btn = row.__fyPinBtn
    if (btn) {
      btn.setAttribute('aria-label', pinned ? 'Unpin conversation' : 'Pin conversation')
      btn.setAttribute('aria-pressed', pinned ? 'true' : 'false')
      btn.setAttribute('title', pinned ? 'Unpin conversation' : 'Pin conversation')
    }
  }

  function innerOf(row) {
    return row.querySelector(':scope > .fy-conv-inner')
  }

  function setOpen(row, open) {
    if (!row) return
    var inner = innerOf(row)
    if (!inner) return
    var actions = row.__fyActions
    if (open) {
      if (openRow && openRow !== row) setOpen(openRow, false)
      openRow = row
      row.classList.add('fy-conv-open')
      inner.style.transform = 'translateX(' + (-ACTION_W) + 'px)'
      if (actions) {
        actions.inert = false
        actions.removeAttribute('aria-hidden')
      }
    } else {
      row.classList.remove('fy-conv-open')
      inner.style.transform = 'translateX(0px)'
      if (actions) {
        actions.inert = true
        actions.setAttribute('aria-hidden', 'true')
      }
      if (openRow === row) openRow = null
    }
  }

  function closeAll() {
    if (openRow) setOpen(openRow, false)
  }

  function onPointerDown(e) {
    if (e.button !== undefined && e.button !== 0) return
    var row = e.currentTarget
    if (e.target && e.target.closest && e.target.closest('.fy-conv-actions')) return
    if (row.__fyDrag) return
    row.__fyDrag = {
      pointerId: e.pointerId,
      x: e.clientX,
      y: e.clientY,
      base: row.classList.contains('fy-conv-open') ? -ACTION_W : 0,
      horizontal: false,
      vertical: false,
      lastX: row.classList.contains('fy-conv-open') ? -ACTION_W : 0,
      moved: false
    }
    try { row.setPointerCapture(e.pointerId) } catch (err) {}
  }

  function onPointerMove(e) {
    var row = e.currentTarget
    var drag = row.__fyDrag
    if (!drag || drag.pointerId !== e.pointerId) return
    var dx = e.clientX - drag.x
    var dy = e.clientY - drag.y

    if (!drag.horizontal) {
      if (Math.abs(dx) < DRAG_START) return
      if (Math.abs(dy) > Math.abs(dx)) { drag.vertical = true; return }
      drag.horizontal = true
      drag.moved = true
      row.classList.add('fy-conv-dragging')
    }
    if (drag.vertical) return

    if (e.cancelable) e.preventDefault()
    var tx = drag.base + dx
    if (tx > 0) tx = 0
    if (tx < -ACTION_W) tx = -ACTION_W
    drag.lastX = tx
    var inner = innerOf(row)
    if (inner) inner.style.transform = 'translateX(' + tx + 'px)'
  }

  function finishDrag(row, cancelled) {
    var drag = row.__fyDrag
    if (!drag) return
    row.__fyDrag = null
    row.classList.remove('fy-conv-dragging')
    if (!drag.horizontal) return
    if (cancelled) {
      setOpen(row, drag.base < 0)
    } else {
      setOpen(row, drag.lastX <= -THRESHOLD)
    }
    row.__fyDragEnd = Date.now()
  }

  function onPointerUp(e) {
    finishDrag(e.currentTarget, false)
  }

  function onPointerCancel(e) {
    finishDrag(e.currentTarget, true)
  }

  function doPin(btn) {
    var row = btn && btn.closest ? btn.closest('a.chat-obj') : null
    if (!row) return
    var id = rowId(row)
    if (id === '') return
    var pins = readPins()
    var idx = pins.indexOf(id)
    if (idx >= 0) pins.splice(idx, 1)
    else pins.push(id)
    writePins(pins)
    applyPinState(row)
    reorder()
    setOpen(row, false)
  }

  function doDelete(btn) {
    var row = btn && btn.closest ? btn.closest('a.chat-obj') : null
    if (!row) return
    setOpen(row, false)
    var original = row.querySelector('[data-delete-conv]')
    if (original) original.click()
  }

  /* 操作区按钮在 window 捕获阶段处理：chat-mobile-list.js 在 document 捕获阶段
   * 监听点击并会对「点中会话行」延迟 80ms 收起抽屉，这里先截断事件，
   * 避免点 Pin/Delete 时移动端抽屉被连带关掉。 */
  window.addEventListener('click', function (e) {
    var t = e.target
    if (!t || !t.closest) return
    var btn = t.closest('.fy-conv-actions button')
    if (!btn) return
    e.preventDefault()
    e.stopPropagation()
    if (btn.classList.contains('fy-conv-pin')) doPin(btn)
    else if (btn.classList.contains('fy-conv-del')) doDelete(btn)
  }, true)

  function mountRow(row) {
    if (!row || mountedRows.has(row)) return
    mountedRows.add(row)

    var inner = document.createElement('div')
    inner.className = 'fy-conv-inner'
    while (row.firstChild) inner.appendChild(row.firstChild)

    var actions = document.createElement('div')
    actions.className = 'fy-conv-actions'
    actions.setAttribute('role', 'group')
    actions.setAttribute('aria-label', 'Conversation actions')
    actions.setAttribute('aria-hidden', 'true')
    actions.inert = true

    var pinBtn = document.createElement('button')
    pinBtn.type = 'button'
    pinBtn.className = 'fy-conv-action fy-conv-pin'
    pinBtn.setAttribute('aria-label', 'Pin conversation')
    pinBtn.setAttribute('aria-pressed', 'false')
    pinBtn.appendChild(makePinSvg())

    var delBtn = document.createElement('button')
    delBtn.type = 'button'
    delBtn.className = 'fy-conv-action fy-conv-del'
    delBtn.setAttribute('aria-label', 'Delete conversation')
    delBtn.appendChild(makeTrashSvg())

    actions.appendChild(pinBtn)
    actions.appendChild(delBtn)
    row.appendChild(inner)
    row.appendChild(actions)

    row.__fyActions = actions
    row.__fyPinBtn = pinBtn

    row.addEventListener('pointerdown', onPointerDown)
    row.addEventListener('pointermove', onPointerMove)
    row.addEventListener('pointerup', onPointerUp)
    row.addEventListener('pointercancel', onPointerCancel)
    row.addEventListener('dragstart', function (e) { e.preventDefault() })

    applyPinState(row)
  }

  function reorder() {
    if (!listEl) return
    var rows = []
    var children = listEl.children
    for (var i = 0; i < children.length; i++) {
      var el = children[i]
      if (el.tagName === 'A' && el.classList.contains('chat-obj')) rows.push(el)
    }
    if (rows.length < 2) return

    var pins = readPins()
    var order = pageOrderMap()
    var indexed = []
    for (i = 0; i < rows.length; i++) {
      var id = rowId(rows[i])
      indexed.push({
        el: rows[i],
        dom: i,
        pinned: id !== '' && pins.indexOf(id) >= 0,
        pos: Object.prototype.hasOwnProperty.call(order, id) ? order[id] : 100000 + i
      })
    }
    indexed.sort(function (a, b) {
      if (a.pinned !== b.pinned) return a.pinned ? -1 : 1
      if (a.pos !== b.pos) return a.pos - b.pos
      return a.dom - b.dom
    })

    var changed = false
    for (i = 0; i < indexed.length; i++) {
      if (indexed[i].el !== rows[i]) { changed = true; break }
    }
    if (!changed) return

    var frag = document.createDocumentFragment()
    for (i = 0; i < indexed.length; i++) frag.appendChild(indexed[i].el)
    listEl.appendChild(frag)
  }

  function sync() {
    if (!listEl) return
    var rows = listEl.querySelectorAll('a.chat-obj')
    for (var i = 0; i < rows.length; i++) {
      mountRow(rows[i])
      applyPinState(rows[i])
    }
    reorder()
  }

  function schedule() {
    if (syncTimer) return
    syncTimer = setTimeout(function () {
      syncTimer = 0
      sync()
    }, 0)
  }

  function attach() {
    var el = document.getElementById('message-list')
    if (!el) {
      setTimeout(attach, 300)
      return
    }
    if (el === listEl) return
    listEl = el
    if (listObserver) listObserver.disconnect()
    listObserver = new MutationObserver(schedule)
    listObserver.observe(el, { childList: true })
    schedule()
  }

  document.addEventListener('click', function (e) {
    var t = e.target
    if (!t || !t.closest) return
    if (t.closest('.fy-conv-actions')) return
    var row = t.closest('#message-list a.chat-obj')
    if (row) {
      if (row.__fyDragEnd && Date.now() - row.__fyDragEnd < 400) {
        row.__fyDragEnd = 0
        e.preventDefault()
        e.stopPropagation()
        return
      }
      if (row.classList.contains('fy-conv-open')) {
        e.preventDefault()
        e.stopPropagation()
        setOpen(row, false)
        return
      }
      if (openRow && openRow !== row) setOpen(openRow, false)
      return
    }
    closeAll()
  }, true)

  if (window.MutationObserver) {
    new MutationObserver(function () {
      if (!document.body.classList.contains('chatlist-open')) closeAll()
    }).observe(document.body, { attributes: true, attributeFilter: ['class'] })
  }

  window.addEventListener('pageshow', function () { closeAll() })
  document.addEventListener('turbo:load', function () { attach() })

  function boot() {
    injectCss()
    attach()
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', boot)
  } else {
    boot()
  }
})()
