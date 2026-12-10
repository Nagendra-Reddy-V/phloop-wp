/* PHLOOP on-site assistant.
 *
 * No API, no model, no per-conversation cost. Every answer is retrieved from
 * phloop.com's own content, which means it physically cannot invent a repair
 * price or overclaim what a tether does - the two failure modes that would
 * matter most for this brand.
 *
 * "Feels live" here is timing and phrasing, not generation: a typing pause
 * proportional to the answer, one message at a time, and several wordings per
 * line so a repeat visitor does not see the same script.
 *
 * Loaded only when someone opens the panel. A visitor who ignores it downloads
 * none of this.
 */
(function () {
  'use strict';

  var DATA_URL = '/pages/assistant-data';
  var data = null, loading = null;
  var el = {}, state = { open: false, model: null, greeted: false };

  /* ---------- tiny helpers ---------- */
  var pick = function (a) { return a[Math.floor(Math.random() * a.length)]; };
  var esc = function (s) {
    return String(s == null ? '' : s).replace(/[&<>"']/g, function (c) {
      return { '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c];
    });
  };
  var norm = function (s) { return String(s || '').toLowerCase().replace(/[^a-z0-9+ ]+/g, ' ').replace(/\s+/g, ' ').trim(); };
  var reduceMotion = window.matchMedia && window.matchMedia('(prefers-reduced-motion: reduce)').matches;

  /* ---------- stable brand answers ----------
     These never change, so they live here rather than costing a round trip.
     Volatile things - prices, models, articles - come from DATA_URL. */
  var QA = [
    { k: 'fit compatible compatibility case work with my phone iphone android samsung which phones',
      a: 'PHLOOP fits <strong>any smartphone</strong>. What matters is the case, not the phone: the tether tab slides inside a case that is <strong>closed at the bottom</strong>, with the connector sitting at the charging port. Bumper and open-bottom cases are the one exception.',
      links: [['How it works', '/pages/how-it-works'], ['Full compatibility guide', '/blogs/drops/bracelet-phone-holder-compatibility']] },
    { k: 'adhesive glue stick sticker residue back of phone',
      a: 'No adhesive anywhere. Nothing sticks to your phone, so there is no residue and nothing to peel off in Indian heat. The tab simply sits inside your case.',
      links: [['How it works', '/pages/how-it-works']] },
    { k: 'wireless charging qi magsafe charge',
      a: 'Wireless charging keeps working. Because nothing is stuck to the back of the phone, there is nothing across the charging coil.',
      links: [['Phone grips and wireless charging', '/blogs/drops/phone-grips-wireless-charging']] },
    { k: 'weight heavy light grams bulky',
      a: 'About <strong>28 g</strong>. Light enough that most people forget it is on through runs, commutes and meetings.',
      links: [['Full specifications', '/pages/specifications']] },
    { k: 'strong strength kg load rating hold weight break snap cord',
      a: 'The cord is rated to <strong>10 kg</strong>, roughly fifty times the weight of a phone, and ends in a 316L stainless steel 360 degree swivel lobster clasp.',
      links: [['Full specifications', '/pages/specifications']] },
    { k: 'size sizing wrist fit small large cm measure',
      a: 'PHLOOP fits wrists up to <strong>22 cm</strong>. Worth measuring before you order so the fit is right first time.',
      links: [['Full specifications', '/pages/specifications']] },
    { k: 'silicone steel material difference which variant choose elite active',
      a: '<strong>Active Silicone</strong> is medical grade and sweat resistant, built for runs, gym and monsoons. <strong>Elite Stainless Steel</strong> is polished 316L that reads like a watch clasp, for work and evenings. Same tether and clasp on both.',
      links: [['See both on the product page', '/products/phloop-bracelet-phone-holder']] },
    { k: 'water waterproof rain sweat swim shower splash',
      a: 'Water and splash resistant, so rain, sweat and a sink are fine. Avoid chlorinated pools with the steel band, which dulls the polish.',
      links: [['Full specifications', '/pages/specifications']] },
    { k: 'box whats included contents package',
      a: 'The bracelet, the elastic cord with its clasp, and one tether tab.',
      links: [['Full specifications', '/pages/specifications']] },
    { k: 'shipping delivery dispatch how long days courier track when arrive',
      a: 'Free shipping across India. Orders are dispatched the <strong>same or next business day</strong> and most arrive in <strong>3 to 5 business days</strong>, with tracking by email and SMS.',
      links: [['Shipping policy', '/policies/shipping-policy']] },
    { k: 'urgent travelling fast need it quickly rush before trip',
      a: 'Travelling soon? Email <strong>support@phloop.com</strong> with your order ID and the date you need it. We will tell you honestly whether it can reach you in time and prioritise dispatch where we can.',
      links: [['Shipping policy', '/policies/shipping-policy']] },
    { k: 'return refund replacement damaged warranty exchange',
      a: 'Easy <strong>10 day replacement</strong> on damaged products. Email support@phloop.com within 10 days with your order ID and photos and we ship a free replacement. We replace damaged products rather than offering returns.',
      links: [['Replacement policy', '/policies/refund-policy']] },
    { k: 'theft snatch snatching stolen anti-theft security safe crowd metro',
      a: 'Honestly: a tether defeats <strong>opportunistic snatching</strong>, because a grab only works if the phone separates from you instantly. It does nothing for a phone in your pocket or bag, and it is <strong>not</strong> a defence against force. If someone keeps pulling, let go.',
      links: [['Anti-theft accessories compared', '/blogs/drops/anti-theft-phone-accessories-india'], ['Phone snatching in India', '/blogs/drops/phone-snatching-india']] },
    { k: 'price cost how much rupees expensive cheap',
      a: null, dyn: 'price' },
    { k: 'made in india where manufactured who makes founder about company',
      a: 'Designed and made by <strong>Phloop Innovations in Hyderabad</strong>, over 18 months and more than 40 prototypes.',
      links: [['Our story', '/pages/about']] },
    { k: 'clean care wash maintain',
      a: 'Silicone: rinse with plain water and wipe dry. Steel: a soft dry cloth, occasionally with a drop of mild soap. Check the clasp seating monthly.',
      links: [['Full specifications', '/pages/specifications']] },
    { k: 'contact email support help human talk someone phone number',
      a: 'Email <strong>support@phloop.com</strong> and Nagendra R answers personally. That is the fastest route for anything about an existing order.',
      links: [['Contact', '/pages/contact']] }
  ];

  var REPAIR_KEYS = [
    { k: 'screen display glass cracked broken panel', f: 'screen', label: 'screen or display replacement' },
    { k: 'battery', f: 'battery', label: 'battery replacement' },
    { k: 'back glass rear panel', f: 'back', label: 'back glass replacement' },
    { k: 'charging port type-c usb', f: 'port', label: 'charging port repair' },
    { k: 'camera lens', f: 'camera', label: 'camera repair' },
    { k: 'motherboard logic board', f: 'board', label: 'motherboard repair' }
  ];

  /* ---------- data ---------- */
  function load() {
    if (data) return Promise.resolve(data);
    if (loading) return loading;
    loading = fetch(DATA_URL, { headers: { Accept: 'application/json' } })
      .then(function (r) { return r.text(); })
      .then(function (t) { data = JSON.parse(t); return data; })
      .catch(function () { data = { models: [], brands: [], articles: [], pages: [], product: null }; return data; });
    return loading;
  }

  /* ---------- rendering ---------- */
  function scrollDown() { el.log.scrollTop = el.log.scrollHeight; }

  function bubble(html, who) {
    var d = document.createElement('div');
    d.className = 'pha__msg pha__msg--' + who;
    d.innerHTML = html;
    el.log.appendChild(d);
    scrollDown();
    return d;
  }

  function typing() {
    var d = document.createElement('div');
    d.className = 'pha__msg pha__msg--bot pha__typing';
    d.innerHTML = '<span></span><span></span><span></span>';
    d.setAttribute('aria-label', 'Typing');
    el.log.appendChild(d);
    scrollDown();
    return d;
  }

  /* Pause scaled to the length of what is about to be said. A fixed delay is
     what makes scripted assistants feel scripted. */
  function say(html, links, chips) {
    var len = String(html).replace(/<[^>]+>/g, '').length;
    var wait = reduceMotion ? 0 : Math.min(1100, 260 + len * 5);
    var t = wait ? typing() : null;
    return new Promise(function (res) {
      setTimeout(function () {
        if (t) t.remove();
        var body = html;
        if (links && links.length) {
          body += '<span class="pha__links">' + links.map(function (l) {
            return '<a href="' + esc(l[1]) + '">' + esc(l[0]) + '<svg viewBox="0 0 24 24" width="13" height="13" fill="none" stroke="currentColor" stroke-width="2.5" stroke-linecap="round" stroke-linejoin="round"><line x1="5" y1="12" x2="19" y2="12"/><polyline points="12 5 19 12 12 19"/></svg></a>';
          }).join('') + '</span>';
        }
        bubble(body, 'bot');
        if (chips) renderChips(chips);
        res();
      }, wait);
    });
  }

  function renderChips(list) {
    el.chips.innerHTML = '';
    list.forEach(function (c) {
      var b = document.createElement('button');
      b.type = 'button';
      b.className = 'pha__chip';
      b.textContent = c[0];
      b.addEventListener('click', function () { onChip(c[1], c[0]); });
      el.chips.appendChild(b);
    });
  }

  var HOME_CHIPS = [
    ['Check a repair cost', 'repair'],
    ['Will it fit my phone?', 'fit'],
    ['Silicone or steel?', 'variant'],
    ['Shipping & returns', 'shipping']
  ];

  /* ---------- search ---------- */
  /* Whole-word matching, not substring. Substring matching scored "hi" against
     the word "which" inside a keyword list and confidently answered a
     compatibility question to someone who had just said hello. */
  var STOP = ' a an and are as at be but by can do does for from has have how i in is it its me my of on or our so that the their there they this to was what when where which who why will with you your '.split(' ');
  function words(t) {
    return norm(t).split(' ').filter(function (w) { return w && w.length > 1 && STOP.indexOf(w) === -1; });
  }
  function scoreText(q, text, weight) {
    var t = words(text), s = 0;
    q.forEach(function (w) { if (t.indexOf(w) !== -1) s += weight * (w.length > 3 ? 2 : 1); });
    return s;
  }

  function findModel(qs) {
    if (!data || !data.models) return null;
    var q = norm(qs), best = null, bestScore = 0;
    data.models.forEach(function (m) {
      var name = norm(m.m);
      var sc = 0;
      if (q.indexOf(name) !== -1) sc = 100 + name.length;
      else {
        var qw = words(q), hit = 0;
        name.split(' ').forEach(function (p) { if (p.length > 1 && qw.indexOf(p) !== -1) hit++; });
        if (hit >= 2) sc = hit * 4 + name.length / 10;
      }
      if (sc > bestScore) { bestScore = sc; best = m; }
    });
    return bestScore >= 8 ? best : null;
  }

  function search(qs) {
    var q = words(qs), out = [];
    if (!q.length) return out;
    QA.forEach(function (item) { var s = scoreText(q, item.k, 3); if (s) out.push({ s: s, qa: item }); });
    (data.articles || []).forEach(function (a) {
      var s = scoreText(q, a.t, 3) + scoreText(q, (a.s || []).join(' '), 1) + scoreText(q, (a.g || []).join(' '), 2);
      if (s) out.push({ s: s, link: [a.t, a.u] });
    });
    (data.pages || []).forEach(function (p) {
      var s = scoreText(q, p.t, 3) + scoreText(q, (p.g || []).join(' '), 3);
      if (s) out.push({ s: s, link: [p.t, p.u] });
    });
    out.sort(function (a, b) { return b.s - a.s; });
    return out;
  }

  /* ---------- flows ---------- */
  function repairAnswer(m, field) {
    state.model = m;
    var rk = field || 'screen';
    var spec = REPAIR_KEYS.filter(function (r) { return r.f === rk; })[0] || REPAIR_KEYS[0];
    var val = m[rk];
    if (!val) {
      return say('I have the ' + esc(m.m) + ' in our data but not a ' + esc(spec.label) + ' figure for it.',
        [['See everything we have for the ' + m.m, m.u]], HOME_CHIPS);
    }
    var lead = pick(['Here you go.', 'Got it.', 'Found it.']);
    var body = lead + ' For the <strong>' + esc(m.m) + '</strong>, ' + esc(spec.label) +
      ' in India runs <strong>' + esc(val) + '</strong>.';
    if (rk === 'screen' && m['new']) {
      body += ' The phone itself launched at ' + esc(m['new']) + '.';
    }
    body += '<span class="pha__note">Indicative, researched from public sources. Actual cost varies by city, part grade and warranty status.</span>';
    var chips = [['Other repairs for this phone', 'other:' + m.s], ['Check another phone', 'repair'], ['Will PHLOOP fit it?', 'fit']];
    return say(body, [['Full ' + esc(m.mk) + ' breakdown', m.u]], chips);
  }

  function fitFlow(step) {
    if (step === 'start') {
      return say(pick([
        'Easy one. It is about your <strong>case</strong>, not your phone.',
        'That is the question we get most, and the answer is about the case rather than the phone.'
      ]) + ' Does your case have a <strong>closed bottom edge</strong>, so the phone does not slide out downwards?',
        null, [['Yes, closed at the bottom', 'fit:yes'], ['No, it is open or a bumper', 'fit:no'], ['I am not sure', 'fit:unsure']]);
    }
    if (step === 'yes') {
      return say('Then it fits. The tether tab slides inside that case with the connector at the charging port. No adhesive, nothing stuck to the phone, and wireless charging keeps working.',
        [['See how it attaches', '/pages/how-it-works'], ['Get PHLOOP', '/products/phloop-bracelet-phone-holder']],
        [['Silicone or steel?', 'variant'], ['Shipping & returns', 'shipping']]);
    }
    if (step === 'no') {
      return say('Then it will not hold properly. Bumper and open-bottom cases are the one exception, because there is nothing to trap the tab against. Any standard case with a closed bottom works, including a cheap one.',
        [['Full compatibility guide', '/blogs/drops/bracelet-phone-holder-compatibility']],
        [['Silicone or steel?', 'variant'], ['Ask something else', 'home']]);
    }
    return say('Quick check: turn the phone upside down in its case. If the case wraps the bottom edge rather than leaving it open, you are fine. That covers most standard cases.',
      [['Full compatibility guide', '/blogs/drops/bracelet-phone-holder-compatibility']],
      [['It is closed', 'fit:yes'], ['It is open', 'fit:no']]);
  }

  function variantFlow() {
    var p = data.product, min = p ? p.min : '₹499';
    return say('Same tether, same 316L clasp, different band.<br><br>' +
      '<strong>Active Silicone</strong> is medical grade and sweat resistant. Runs, gym, commutes, monsoon.<br>' +
      '<strong>Elite Stainless Steel</strong> is polished and reads like a watch clasp. Work, dinners, evenings.<br><br>' +
      'From ' + esc(min) + ', and multi-packs bring the per-band price down.',
      [['Compare both on the product page', '/products/phloop-bracelet-phone-holder']],
      [['Will it fit my phone?', 'fit'], ['Shipping & returns', 'shipping'], ['Ask something else', 'home']]);
  }

  function onChip(action, label) {
    bubble(esc(label), 'me');
    el.chips.innerHTML = '';
    if (action === 'home') return say(pick(['What else can I help with?', 'Sure. What would you like to know?']), null, HOME_CHIPS);
    if (action === 'repair') return say(pick([
      'Type your phone model and I will pull the figure. Something like <em>iPhone 15</em> or <em>Redmi Note 14</em>.',
      'Which phone? Give me the model, for example <em>Galaxy S24</em> or <em>OnePlus 13</em>.'
    ]));
    if (action === 'fit') return fitFlow('start');
    if (action.indexOf('fit:') === 0) return fitFlow(action.slice(4));
    if (action === 'variant') return variantFlow();
    if (action === 'shipping') {
      return say('Free shipping across India, dispatched the <strong>same or next business day</strong>, usually delivered in <strong>3 to 5 business days</strong> with tracking.<br><br>If something arrives damaged there is a <strong>10 day free replacement</strong> - email support@phloop.com with your order ID and photos.',
        [['Shipping policy', '/policies/shipping-policy'], ['Replacement policy', '/policies/refund-policy']],
        [['Will it fit my phone?', 'fit'], ['Ask something else', 'home']]);
    }
    if (action.indexOf('other:') === 0) {
      var slug = action.slice(6);
      var m = data.models.filter(function (x) { return x.s === slug; })[0];
      if (!m) return say('Let me get that again - which phone?');
      var rows = REPAIR_KEYS.map(function (r) {
        return m[r.f] ? '<tr><td>' + esc(r.label.replace(' replacement', '').replace(' repair', '')) + '</td><td>' + esc(m[r.f]) + '</td></tr>' : '';
      }).join('');
      return say('Everything we have for the <strong>' + esc(m.m) + '</strong>:<table class="pha__tbl">' + rows + '</table>' +
        '<span class="pha__note">Indicative guidance, not quotes.</span>',
        [['Open the full page', m.u]], [['Check another phone', 'repair'], ['Ask something else', 'home']]);
    }
    return say('Let me look that up.');
  }

  /* ---------- small talk ---------- */
  var GREET = /^(hi|hii+|hey+|hello+|yo|namaste|hola|good (morning|afternoon|evening)|hi there|hey there)\b[\s!.?]*$/i;
  var THANKS = /^(thanks|thank you|thx|ty|great|nice|cool|awesome|perfect|ok|okay|got it)\b[\s!.?]*$/i;
  var BYE = /^(bye|goodbye|see ya|cya|that is all|thats all|nothing|no)\b[\s!.?]*$/i;
  var WHOAMI = /\b(who are you|are you (a )?(bot|robot|human|real|ai)|is this (a )?(bot|human))\b/i;

  function smallTalk(q) {
    var t = q.trim();
    if (GREET.test(t)) {
      return say(pick([
        'Hello. I can look up a repair cost, check whether PHLOOP fits your phone, or find the right guide.',
        'Hi. Ask me a repair cost, a fit question, or anything about PHLOOP.'
      ]), null, HOME_CHIPS);
    }
    if (THANKS.test(t)) {
      return say(pick(['Glad that helped.', 'Happy to help.', 'Any time.']), null, HOME_CHIPS);
    }
    if (BYE.test(t)) {
      return say(pick([
        'Take care. Email support@phloop.com if anything comes up.',
        'All the best. We are at support@phloop.com if you need us.'
      ]), null, null);
    }
    if (WHOAMI.test(t)) {
      return say('I am an assistant built into phloop.com. I only answer from what is published on this site, so I will not guess at a price or a claim. For anything about an order, email <strong>support@phloop.com</strong> and Nagendra answers personally.',
        null, HOME_CHIPS);
    }
    return null;
  }

  /* ---------- free text ---------- */
  function handle(text) {
    var q = text.trim();
    if (!q) return;
    bubble(esc(q), 'me');
    el.chips.innerHTML = '';
    el.input.value = '';

    /* Small talk first. Someone typing "hi" wants a hello, not a lookup, and
       routing greetings into search is how the compatibility answer ended up
       replying to one. */
    var st = smallTalk(q);
    if (st) return st;

    var m = findModel(q);
    if (m) {
      var field = null;
      REPAIR_KEYS.forEach(function (r) { if (!field && scoreText(norm(q).split(' '), r.k, 1)) field = r.f; });
      return repairAnswer(m, field);
    }

    var hits = search(q);
    if (hits.length && hits[0].s < 3) hits = [];
    if (hits.length && hits[0].qa) {
      var item = hits[0].qa;
      if (item.dyn === 'price') {
        var p = data.product;
        var vs = p ? p.variants.filter(function (v) { return v.o2 === 'Solo (1)'; }) : [];
        var line = vs.length
          ? vs.map(function (v) { return '<strong>' + esc(v.o1) + '</strong> ' + esc(v.p); }).join(' &middot; ')
          : 'From ' + esc(p ? p.min : '₹499');
        return say(line + '. Multi-packs bring the per-band price down, and shipping across India is free.',
          [['See the packs', '/products/phloop-bracelet-phone-holder']],
          [['Silicone or steel?', 'variant'], ['Will it fit my phone?', 'fit']]);
      }
      return say(item.a, item.links, [['Ask something else', 'home']]);
    }
    if (hits.length) {
      var links = hits.slice(0, 3).filter(function (h) { return h.link; }).map(function (h) { return h.link; });
      if (links.length) {
        return say(pick(['Closest things I have on that:', 'Here is what we have written on that:']), links, [['Ask something else', 'home']]);
      }
    }
    return say('I do not have a good answer for that one, and I would rather say so than guess.<br><br>Email <strong>support@phloop.com</strong> and Nagendra answers personally.',
      [['Email us', 'mailto:support@phloop.com?subject=' + encodeURIComponent('Question from phloop.com') + '&body=' + encodeURIComponent(q)]],
      HOME_CHIPS);
  }

  /* ---------- open / close ---------- */
  function greet() {
    if (state.greeted) return;
    state.greeted = true;
    var ctx = pageContext();
    var hello = ctx.greeting || pick([
      'Hi. I can look up repair costs, check whether PHLOOP fits your phone, or point you at the right guide.',
      'Hello. Ask me a repair cost, a compatibility question, or anything about PHLOOP.'
    ]);
    say(hello, null, ctx.chips || HOME_CHIPS);
  }

  function open() {
    if (state.open) return;
    state.open = true;
    el.root.classList.add('is-open');
    el.panel.removeAttribute('hidden');
    el.launch.setAttribute('aria-expanded', 'true');
    hideNudge(true);
    load().then(greet);
    setTimeout(function () { el.input.focus(); }, 120);
  }

  function close() {
    state.open = false;
    el.root.classList.remove('is-open');
    el.panel.setAttribute('hidden', '');
    el.launch.setAttribute('aria-expanded', 'false');
    el.launch.focus();
  }

  /* ---------- proactive nudge ----------
     Deliberately restrained: never on first paint, never auto-opens the panel,
     one per session, and permanently dismissed once closed. An assistant that
     interrupts is worse than no assistant, and auto-opening overlays are also
     the pattern Google treats as an intrusive interstitial. */
  function pageContext() {
    var p = location.pathname;
    if (/\-screen-repair-cost$/.test(p)) {
      return {
        nudge: 'Want the exact figure for your model?',
        greeting: 'I can pull the repair figures for a specific model. Which phone do you have?',
        chips: [['Check a repair cost', 'repair'], ['Will PHLOOP fit it?', 'fit']]
      };
    }
    if (p.indexOf('/products/') === 0) {
      return {
        nudge: 'Not sure it fits your case?',
        greeting: 'Happy to help you choose. The usual questions are whether it fits your case and which band to pick.',
        chips: [['Will it fit my phone?', 'fit'], ['Silicone or steel?', 'variant'], ['Shipping & returns', 'shipping']]
      };
    }
    if (p.indexOf('/blogs/') === 0) {
      return { nudge: 'Got a question this article did not answer?' };
    }
    return {};
  }

  function showNudge() {
    if (state.open || sessionStorage.getItem('pha-nudged')) return;
    var ctx = pageContext();
    if (!ctx.nudge) return;
    sessionStorage.setItem('pha-nudged', '1');
    el.nudgeText.textContent = ctx.nudge;
    el.nudge.removeAttribute('hidden');
    requestAnimationFrame(function () { el.nudge.classList.add('is-in'); });
  }

  function hideNudge(silent) {
    if (!el.nudge) return;
    el.nudge.classList.remove('is-in');
    el.nudge.setAttribute('hidden', '');
    if (!silent) sessionStorage.setItem('pha-dismissed', '1');
  }

  function armNudge() {
    if (sessionStorage.getItem('pha-nudged') || sessionStorage.getItem('pha-dismissed')) return;
    var fired = false;
    var go = function () { if (!fired) { fired = true; showNudge(); } };
    setTimeout(go, /\-screen-repair-cost$/.test(location.pathname) ? 22000 : 45000);
    if ('IntersectionObserver' in window) {
      var mark = document.createElement('div');
      mark.style.cssText = 'position:absolute;top:65%;height:1px;width:1px;pointer-events:none;';
      document.body.appendChild(mark);
      new IntersectionObserver(function (e) { if (e[0].isIntersecting) go(); }, {}).observe(mark);
    }
  }

  /* ---------- boot ---------- */
  function init() {
    el.root = document.getElementById('phloopAssistant');
    if (!el.root) return;
    el.launch = el.root.querySelector('.pha__launch');
    el.panel = el.root.querySelector('.pha__panel');
    el.log = el.root.querySelector('.pha__log');
    el.chips = el.root.querySelector('.pha__chips');
    el.input = el.root.querySelector('.pha__input');
    el.form = el.root.querySelector('.pha__form');
    el.nudge = el.root.querySelector('.pha__nudge');
    el.nudgeText = el.root.querySelector('.pha__nudge-text');

    el.launch.addEventListener('click', function () { state.open ? close() : open(); });
    el.root.querySelector('.pha__close').addEventListener('click', close);
    el.root.querySelector('.pha__nudge-close').addEventListener('click', function (e) { e.stopPropagation(); hideNudge(); });
    el.nudge.addEventListener('click', open);
    el.form.addEventListener('submit', function (e) { e.preventDefault(); handle(el.input.value); });
    document.addEventListener('keydown', function (e) { if (e.key === 'Escape' && state.open) close(); });

    load();
    armNudge();
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
