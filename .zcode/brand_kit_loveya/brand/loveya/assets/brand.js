/**
 * 品牌名按访问域名自动切换
 * 主域名 loveya.ai；同一个站以后若挂 loveya.live / loveya.chat 等推广域名，
 * 本脚本在打开页面时把品牌后缀换成对应域名，页面文案统一按「Loveya.AI」写。
 * 覆盖范围：<title>、所有 <meta content>（description / og:title / og:description /
 * og:site_name / apple-mobile-web-app-title …）、正文里的 "Loveya.AI" 文本、页脚 logo 的 <em>。
 * 其它域名（本地预览、测试域名等）保持「Loveya.AI」不变。
 */
(function () {
  'use strict'

  /* 本店只收 USDT：让 purchasePoints.js / subscriptions.js 按后台实际启用的通道渲染，
     而不是写死 BTC/ETH/LTC。没设这个开关的站点（sugus/heygirl/kiss）行为完全不变。 */
  window.PAY_COINS_DYNAMIC = true

  var DOMAINS = ['loveya.ai', 'loveya.live', 'loveya.chat', 'loveya.me']
  var DEFAULT_BRAND = 'Loveya.AI'

  function brandOf(host) {
    host = String(host || '').toLowerCase().replace(/^www\./, '')
    for (var i = 0; i < DOMAINS.length; i++) {
      var d = DOMAINS[i]
      if (host === d || host.slice(-(d.length + 1)) === '.' + d) {
        var tld = d.split('.')[1]
        // AI 全大写（与词标 loveya.AI 一致），其它后缀首字母大写
        return 'Loveya.' + (tld === 'ai' ? 'AI' : tld.charAt(0).toUpperCase() + tld.slice(1))
      }
    }
    return DEFAULT_BRAND
  }

  var brand = brandOf(location.hostname)
  window.LOVEYA_BRAND = brand
  if (brand === DEFAULT_BRAND) return

  var RE = /Loveya\.AI/g

  function swap(s) {
    return String(s).replace(RE, brand)
  }

  // 标题 + meta（此时 <head> 已解析完，能拿到 title / description / og:*）
  function applyHead() {
    if (document.title && document.title.indexOf('Loveya.AI') >= 0) {
      document.title = swap(document.title)
    }
    var metas = document.querySelectorAll('meta[content]')
    for (var i = 0; i < metas.length; i++) {
      var c = metas[i].getAttribute('content')
      if (c && c.indexOf('Loveya.AI') >= 0) metas[i].setAttribute('content', swap(c))
    }
  }

  // 正文文本节点（跳过 script / style / textarea，避免动到代码）
  function applyBody() {
    if (!document.body || !window.NodeFilter) return
    var walker = document.createTreeWalker(document.body, NodeFilter.SHOW_TEXT, null)
    var hits = []
    var n
    while ((n = walker.nextNode())) {
      if (n.nodeValue && n.nodeValue.indexOf('Loveya.AI') >= 0) hits.push(n)
    }
    for (var i = 0; i < hits.length; i++) {
      var p = hits[i].parentNode
      if (!p) continue
      var tag = p.nodeName
      if (tag === 'SCRIPT' || tag === 'STYLE' || tag === 'TEXTAREA') continue
      hits[i].nodeValue = swap(hits[i].nodeValue)
    }
  }

  // 页脚 logo 是「loveya」+ 粉色 <em>.AI</em> 两段，文本节点替换覆盖不到，这里单独改后缀
  function applyLogo() {
    var suffix = '.' + brand.split('.')[1]
    var ems = document.querySelectorAll('.c-footer-brand .logo em')
    for (var i = 0; i < ems.length; i++) ems[i].textContent = suffix
  }

  function applyAll() {
    applyBody()
    applyLogo()
  }

  applyHead()
  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', applyAll)
  } else {
    applyAll()
  }
})()
