// Shared home footer. The original markup remains available without JS.
;(function () {
  const faq = document.querySelector('.c-faq')
  const footer = document.querySelector('.c-footer')
  if (!faq || !footer || document.querySelector('.hf-end')) return
  const brand = document.getElementById('experienceBrand').textContent.trim()
  const domain = brand + (/^heygirl$/i.test(brand) ? '.live' : '.ai')
  const questions = [
    [
        "What is {brand}?",
        "{brand} is an AI companion platform where you can create personalised virtual characters or chat instantly with our featured AI characters in immersive, private conversations — all within a safe and private space."
    ],
    [
        "Can I create my own AI girlfriend?",
        "Yes. The creation flow lets you customise appearance, age range, personality and voice, so your companion matches exactly what you have in mind."
    ],
    [
        "Can my companion send images, voice or video?",
        "Absolutely. Your companion supports chat, voice and AI image generation, and she can respond in the medium that fits the moment."
    ],
    [
        "Do I need to install anything to talk to my AI GF?",
        "No installation needed. You can access the site directly from your desktop or mobile browser, anytime and anywhere."
    ],
    [
        "Is chatting with my AI girlfriend private and secure?",
        "Yes. Your conversations are kept private to your account. Your chat history stays under your control and is never shared or sold."
    ],
    [
        "What model does {domain} use?",
        "{domain} uses its own in-house chat model. Our Privacy Policy explains how we process chat messages and character memory, how long we retain them, and how to request deletion."
    ],
    [
        "Is {domain} free?",
        "{domain} offers paid token packs and membership options. See the public pricing page for currently listed packs and the Terms of Service for purchase terms."
    ],
    [
        "Where can I get product updates?",
        "Follow the official {domain} Telegram channel for community and product updates."
    ]
]
  const articles = [
    [
        "An AI companion for every moment",
        "Whether you are after a light-hearted chat at the end of a long day or a deeper conversation when you need someone to listen, an AI girlfriend is always there. Built with personality modelling and memory, she picks up on what you like, remembers the details that matter and replies in a way that feels natural rather than scripted. Unlike a static chatbot, she evolves with every exchange — adjusting tone, humour and emotional intelligence to match your vibe."
    ],
    [
        "You set the tone in every chat, voice and image",
        "This is not just texting with a robot. Conversations flow, with your companion picking up on your tone and keeping things fresh and personal. She remembers your stories, follows up on what you told her last week and never makes you repeat yourself. Choose the voice you like — soft and comforting, bold and confident or anything in between — and generate images of her in the outfits, poses and scenes you imagine."
    ],
    [
        "Build a companion that grows with you",
        "Creating your own companion starts with the basics: pick a look, choose an age range and dial in the personality — bubbly, calm, cheeky or nurturing. Add a voice you love, sprinkle in some hobbies, and you have someone who is not just a companion, but your kind of real."
    ]
]
  const icons = [
    "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"24\" height=\"24\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M13.997 4a2 2 0 0 1 1.76 1.05l.486.9A2 2 0 0 0 18.003 7H20a2 2 0 0 1 2 2v9a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V9a2 2 0 0 1 2-2h1.997a2 2 0 0 0 1.759-1.048l.489-.904A2 2 0 0 1 10.004 4z\"></path><circle cx=\"12\" cy=\"13\" r=\"3\"></circle></svg>",
    "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"24\" height=\"24\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><circle cx=\"12\" cy=\"12\" r=\"4\"></circle><path d=\"M16 8v5a3 3 0 0 0 6 0v-1a10 10 0 1 0-4 8\"></path></svg>",
    "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"24\" height=\"24\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M5 5a2 2 0 0 1 3.008-1.728l11.997 6.998a2 2 0 0 1 .003 3.458l-12 7A2 2 0 0 1 5 19z\"></path></svg>",
    "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"24\" height=\"24\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"2\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M2.992 16.342a2 2 0 0 1 .094 1.167l-1.065 3.29a1 1 0 0 0 1.236 1.168l3.413-.998a2 2 0 0 1 1.099.092 10 10 0 1 0-4.777-4.719\"></path></svg>",
    "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"24\" height=\"24\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.9\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M15 21v-8a1 1 0 0 0-1-1h-4a1 1 0 0 0-1 1v8\"></path><path d=\"M3 10a2 2 0 0 1 .709-1.528l7-6a2 2 0 0 1 2.582 0l7 6A2 2 0 0 1 21 10v9a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z\"></path></svg>",
    "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"24\" height=\"24\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.9\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><rect width=\"18\" height=\"11\" x=\"3\" y=\"11\" rx=\"2\" ry=\"2\"></rect><path d=\"M7 11V7a5 5 0 0 1 10 0v4\"></path></svg>",
    "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"24\" height=\"24\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.9\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M11.017 2.814a1 1 0 0 1 1.966 0l1.051 5.558a2 2 0 0 0 1.594 1.594l5.558 1.051a1 1 0 0 1 0 1.966l-5.558 1.051a2 2 0 0 0-1.594 1.594l-1.051 5.558a1 1 0 0 1-1.966 0l-1.051-5.558a2 2 0 0 0-1.594-1.594l-5.558-1.051a1 1 0 0 1 0-1.966l5.558-1.051a2 2 0 0 0 1.594-1.594z\"></path><path d=\"M20 2v4\"></path><path d=\"M22 4h-4\"></path><circle cx=\"4\" cy=\"20\" r=\"2\"></circle></svg>",
    "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"24\" height=\"24\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.9\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M2.992 16.342a2 2 0 0 1 .094 1.167l-1.065 3.29a1 1 0 0 0 1.236 1.168l3.413-.998a2 2 0 0 1 1.099.092 10 10 0 1 0-4.777-4.719\"></path></svg>",
    "<svg xmlns=\"http://www.w3.org/2000/svg\" width=\"24\" height=\"24\" viewBox=\"0 0 24 24\" fill=\"none\" stroke=\"currentColor\" stroke-width=\"1.9\" stroke-linecap=\"round\" stroke-linejoin=\"round\" aria-hidden=\"true\"><path d=\"M11.562 3.266a.5.5 0 0 1 .876 0L15.39 8.87a1 1 0 0 0 1.516.294L21.183 5.5a.5.5 0 0 1 .798.519l-2.834 10.246a1 1 0 0 1-.956.734H5.81a1 1 0 0 1-.957-.734L2.02 6.02a.5.5 0 0 1 .798-.519l4.276 3.664a1 1 0 0 0 1.516-.294z\"></path><path d=\"M5 21h14\"></path></svg>"
]
  const social = [...footer.querySelectorAll('[data-social-link]')]
  const esc = value => String(value).replace(/&/g,'&amp;').replace(/</g,'&lt;').replace(/>/g,'&gt;').replace(/"/g,'&quot;')
  const copy = text => esc(text.replace(/\{domain\}/g,domain).replace(/\{brand\}/g,brand))
  if (!social.some(a => a.dataset.socialLink === 'telegram')) {
    questions[7][1] = 'Visit the Help Center for product information and support.'
  }
  const end = document.createElement('div')
  end.className = 'hf-end'
  end.innerHTML = `
    <div class="hf-inset">
      <section class="hf-faq">
        <h2>${esc(brand)} FAQ</h2>
        <div id="faqList">${questions.map(([q,a],i) => `
          <div class="hf-item">
            <button type="button" aria-expanded="${!i}" aria-controls="hf-answer-${i}">
              <span>${copy(q)}</span>
              <svg width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="m6 9 6 6 6-6"/></svg>
            </button>
            <div class="hf-answer" id="hf-answer-${i}" aria-hidden="${!!i}"><div><p>${copy(a)}</p></div></div>
          </div>`).join('')}
        </div>
      </section>
      ${articles.map(([title,text]) => `<section class="hf-article"><h3>${copy(title)}</h3><p>${copy(text)}</p></section>`).join('')}
    </div>
    <footer class="hf-footer">
      <div class="hf-frame">
        <div class="hf-columns">
          <div class="hf-info">
            <a href="./Home.html" class="hf-logo"></a>
            <p>${esc(brand)} powers immersive experiences that feel real, allowing users to generate images and create AI characters.</p>
            <div class="hf-contact"><p>Contacts:</p><p>${esc(footer.querySelector('.c-footer-addr').textContent.trim())}</p></div>
          </div>
        </div>
        <div class="hf-line">
          <div>© 2026 ${esc(brand)}. All Rights Reserved<span>18+ only · All characters are fictional and AI-generated</span></div>
          <div class="hf-badges">
            ${icons.slice(0,4).map(svg => '<span aria-hidden="true">'+svg+'</span>').join('')}
            <b>2257</b><b>VISA</b><b>MC</b>
          </div>
        </div>
      </div>
    </footer>`
  const logo = document.querySelector('.c-topbar a img[src*="wordmark"],.c-topbar a img')
  const logoSlot = end.querySelector('.hf-logo')
  if (logo) {
    const img = new Image()
    img.src = logo.currentSrc || logo.src
    img.alt = brand
    img.onerror = () => {logoSlot.textContent = brand}
    logoSlot.append(img)
  } else logoSlot.textContent = brand
  if (social.length) {
    const row = document.createElement('p')
    row.append('Community: ')
    social.forEach((a,i) => {
      if (i) row.append(' · ')
      a.querySelector('svg')?.remove()
      row.append(a)
    })
    end.querySelector('.hf-contact').append(row)
  }
  const groups = footer.querySelectorAll('.c-footer-cols > div')
  for (const i of [1,0,2,3]) {
    const group = groups[i]
    group.querySelector('.c-footer-badges')?.remove()
    if (i === 1) group.querySelector('a').textContent = brand
    end.querySelector('.hf-columns').append(group)
  }
  // Keep site-specific category and language links accessible from the copyright row.
  const hubs = document.querySelectorAll('.c-home .k-hub')
  if (hubs.length) {
    const toggle = document.createElement('button')
    toggle.type = 'button'
    toggle.textContent = 'Browse & languages'
    toggle.setAttribute('aria-expanded','false')
    const panel = document.createElement('div')
    panel.hidden = true
    panel.append(...hubs)
    end.querySelector('.hf-frame').append(panel)
    const legal = end.querySelector('.hf-line > div')
    legal.firstChild.after(' · ',toggle)
    function showHubs(show) {
      panel.hidden = !show
      toggle.setAttribute('aria-expanded',String(show))
    }
    toggle.onclick = () => showHubs(panel.hidden)
    function jump() {
      const hub = [...hubs].find(el => '#'+el.id === location.hash)
      if (hub) { showHubs(true); hub.scrollIntoView() }
    }
    window.addEventListener('hashchange',jump)
    requestAnimationFrame(jump)
  }
  const buttons = end.querySelectorAll('.hf-item button')
  buttons.forEach(button => button.addEventListener('click', () => {
    const open = button.getAttribute('aria-expanded') !== 'true'
    buttons.forEach(b => {
      b.setAttribute('aria-expanded',String(open && b === button))
      b.nextElementSibling.setAttribute('aria-hidden',String(!open || b !== button))
    })
  }))
  document.querySelector('.c-prose')?.remove()
  footer.remove()
  faq.replaceWith(end)
  const links = [['Home','Home'],['Private','private_content'],['Create','createCharacter'],['Chat','Chat'],['Premium','Subscriptions']]
  const nav = document.createElement('nav')
  nav.className = 'hf-dock'
  nav.setAttribute('aria-label','Mobile navigation')
  nav.innerHTML = links.map(([title,page],i) =>
    `<a href="./${page}.html" data-turbo="false" ${i===0?'aria-current="page"':''}><span>${icons[4+i]}</span>${title}</a>`).join('')
  document.body.append(nav)
  document.body.classList.add('hf-ready')
})()

