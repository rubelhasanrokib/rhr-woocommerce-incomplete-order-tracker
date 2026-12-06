(function () {
  'use strict';
  if (!window.RHR_IOT || !window.RHR_IOT.ajaxUrl) return;
  if (window.RHR_IOT.orderReceived) return; // thank-you page: never capture

  // ---- First-touch traffic attribution (stored for 30 days) ----
  var ATTR_KEY = 'rhr_iot_attr_v1';
  function readAttr() { try { var a = JSON.parse(localStorage.getItem(ATTR_KEY) || 'null'); if (a && a.t && (Date.now() - a.t) < 2592000000) return a; } catch (e) {} return null; }
  (function storeAttr() {
    try {
      var q = new URLSearchParams(window.location.search);
      var ref = document.referrer || '';
      var external = ref && ref.indexOf(window.location.hostname) === -1;
      var ids = ['fbclid', 'ttclid', 'gclid', 'gbraid', 'wbraid', 'sclid'].filter(function (k) { return q.get(k); }).join(',');
      var hasUtm = q.get('utm_source') || ids;
      var cur = readAttr();
      if (hasUtm || (external && !cur)) {
        localStorage.setItem(ATTR_KEY, JSON.stringify({
          t: Date.now(), s: q.get('utm_source') || '', m: q.get('utm_medium') || '', c: q.get('utm_campaign') || '',
          r: external ? ref.slice(0, 500) : '', l: window.location.href.slice(0, 500), i: ids
        }));
      }
    } catch (e) {}
  }());

  var timer = null;
  var blockTimer = null;
  var requestInFlight = false;
  var lastSignature = '';
  var lastBlockPhone = '';
  var activeForm = null;
  var tokenKey = 'rhr_iot_visitor_token_v2';
  var deviceFpKey = 'rhr_iot_device_fingerprint_v1';
  var DEVICE_FP = '';

  function clean(v) { return typeof v === 'string' ? v.trim() : ''; }
  function esc(v) { return clean(v); }

  function randomToken() {
    try {
      if (window.crypto && window.crypto.getRandomValues) {
        var a = new Uint8Array(32); window.crypto.getRandomValues(a);
        return Array.prototype.map.call(a, function (x) { return ('0' + x.toString(16)).slice(-2); }).join('');
      }
    } catch (e) {}
    var s = String(Date.now()) + Math.random() + String(performance && performance.now ? performance.now() : '');
    return (s + navigator.userAgent).replace(/[^a-z0-9]/gi, '').slice(0, 64).padEnd(64, '0');
  }

  function getCookie() {
    var m = document.cookie.match(/(?:^|; )rhr_iot_visitor=([a-f0-9]{64})/);
    return m ? m[1] : '';
  }
  function setCookie(t) {
    try { document.cookie = 'rhr_iot_visitor=' + t + '; Max-Age=31536000; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : ''); } catch (e) {}
  }
  function visitorToken() {
    var t = getCookie();
    if (!t) { try { t = localStorage.getItem(tokenKey) || ''; } catch (e) {} }
    if (!/^[a-f0-9]{64}$/.test(t)) t = randomToken();
    setCookie(t);
    try { localStorage.setItem(tokenKey, t); } catch (e) {}
    return t;
  }

  function simpleHash64(input) {
    // Deterministic 64-hex browser identity. This is an identifier, not
    // security material. It lets the server compare the same browser/device
    // without storing raw browser characteristics.
    var h1 = 0x811c9dc5, h2 = 0x9e3779b9, h3 = 0x85ebca6b, h4 = 0xc2b2ae35;
    input = String(input || '');
    for (var i = 0; i < input.length; i++) {
      var c = input.charCodeAt(i);
      h1 = Math.imul(h1 ^ c, 16777619);
      h2 = Math.imul(h2 ^ (c + i), 2246822519);
      h3 = Math.imul(h3 ^ (c << (i % 8)), 3266489917);
      h4 = Math.imul(h4 ^ (c + 31), 668265263);
    }
    function hx(n) { return ('00000000' + (n >>> 0).toString(16)).slice(-8); }
    return hx(h1) + hx(h2) + hx(h3) + hx(h4) + hx(h1 ^ h3) + hx(h2 ^ h4) + hx(h1 ^ h2) + hx(h3 ^ h4);
  }

  function buildDeviceFingerprint() {
    var screenPart = window.screen ? [
      window.screen.width || 0, window.screen.height || 0,
      window.screen.availWidth || 0, window.screen.availHeight || 0,
      window.screen.colorDepth || 0, window.screen.pixelDepth || 0
    ].join('x') : '';
    var tz = '';
    try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
    var parts = [
      // Deliberately avoid the full User-Agent so the same physical device
      // has a better chance of matching across normal/in-app browsers.
      navigator.platform || '',
      navigator.language || '',
      (navigator.languages || []).join(','),
      tz,
      screenPart,
      window.devicePixelRatio || 1,
      navigator.hardwareConcurrency || 0,
      navigator.deviceMemory || 0,
      navigator.maxTouchPoints || 0,
      ('ontouchstart' in window) ? 1 : 0
    ];
    return simpleHash64(parts.join('|'));
  }

  // ---- Strong device fingerprint (v2) ----
  // Same phone/PC keeps the same value even after clearing cookies, using
  // incognito, or typing another name/number. Built from how this device
  // draws graphics (canvas + WebGL GPU), its screen, fonts and system settings.
  function canvasPrint() {
    try {
      var c = document.createElement('canvas'); c.width = 280; c.height = 60;
      var x = c.getContext('2d'); if (!x) return '';
      x.textBaseline = 'top'; x.font = "16px 'Arial'"; x.fillStyle = '#f60'; x.fillRect(120, 1, 70, 22);
      x.fillStyle = '#069'; x.fillText('RHR অর্ডার ✓ Cwm fjordbank 😃', 2, 15);
      x.fillStyle = 'rgba(102,204,0,0.7)'; x.font = "18px 'Times New Roman'"; x.fillText('Bangladesh 0171', 4, 34);
      var g = x.createLinearGradient(0, 0, 280, 0); g.addColorStop(0, '#f00'); g.addColorStop(1, '#00f');
      x.fillStyle = g; x.beginPath(); x.arc(230, 30, 18, 0, Math.PI * 2, true); x.fill();
      return simpleHash64(c.toDataURL());
    } catch (e) { return ''; }
  }
  function webglPrint() {
    try {
      var c = document.createElement('canvas');
      var gl = c.getContext('webgl') || c.getContext('experimental-webgl');
      if (!gl) return '';
      var dbg = gl.getExtension('WEBGL_debug_renderer_info');
      var v = dbg ? gl.getParameter(dbg.UNMASKED_VENDOR_WEBGL) : gl.getParameter(gl.VENDOR);
      var r = dbg ? gl.getParameter(dbg.UNMASKED_RENDERER_WEBGL) : gl.getParameter(gl.RENDERER);
      return [v, r, gl.getParameter(gl.MAX_TEXTURE_SIZE), gl.getParameter(gl.MAX_RENDERBUFFER_SIZE), (gl.getSupportedExtensions() || []).length].join('~');
    } catch (e) { return ''; }
  }
  function fontPrint() {
    try {
      var list = ['Arial', 'Verdana', 'Times New Roman', 'Courier New', 'Georgia', 'Trebuchet MS', 'Roboto', 'Noto Sans', 'Noto Sans Bengali', 'SolaimanLipi', 'Kalpurush', 'Nirmala UI', 'Vrinda', 'Segoe UI', 'Helvetica Neue', 'San Francisco', 'Calibri', 'Cambria', 'Ubuntu', 'Samsung Sans', 'MIUI', 'Comic Sans MS'];
      var c = document.createElement('canvas').getContext('2d'); if (!c) return '';
      var base = ['monospace', 'serif', 'sans-serif'], txt = 'mmmmmmmmlli1অআক', w = {}, out = [];
      base.forEach(function (b) { c.font = '32px ' + b; w[b] = c.measureText(txt).width; });
      list.forEach(function (f) { for (var i = 0; i < base.length; i++) { c.font = "32px '" + f + "'," + base[i]; if (c.measureText(txt).width !== w[base[i]]) { out.push(f); break; } } });
      return out.join(',');
    } catch (e) { return ''; }
  }
  function deviceFingerprint() {
    if (DEVICE_FP) return DEVICE_FP;
    var tz = ''; try { tz = Intl.DateTimeFormat().resolvedOptions().timeZone || ''; } catch (e) {}
    var sc = window.screen || {};
    var parts = [
      'v2', canvasPrint(), webglPrint(), fontPrint(),
      [sc.width, sc.height, sc.colorDepth, window.devicePixelRatio || 1].join('x'),
      tz, new Date().getTimezoneOffset(), navigator.platform || '', (navigator.languages || [navigator.language]).join(','),
      navigator.hardwareConcurrency || 0, navigator.deviceMemory || 0, navigator.maxTouchPoints || 0
    ];
    DEVICE_FP = simpleHash64(parts.join('|'));
    try { document.cookie = 'rhr_iot_dfp2=' + DEVICE_FP + '; Max-Age=31536000; Path=/; SameSite=Lax' + (location.protocol === 'https:' ? '; Secure' : ''); } catch (e) {}
    return DEVICE_FP;
  }

  var VISITOR = visitorToken();
  deviceFingerprint();

  function fields(root) { return Array.prototype.slice.call((root || document).querySelectorAll('input,select,textarea')); }
  function identity(el) {
    var label = '';
    try { if (el.id) { var l = document.querySelector('label[for="' + CSS.escape(el.id) + '"]'); if (l) label = l.textContent; } } catch (e) {}
    return clean((el.name || '') + ' ' + (el.id || '') + ' ' + (el.autocomplete || '') + ' ' + (el.placeholder || '') + ' ' + label).toLowerCase();
  }
  function val(root, patterns) {
    var els = fields(root);
    for (var i=0;i<els.length;i++) {
      var key=identity(els[i]);
      for (var j=0;j<patterns.length;j++) if (patterns[j].test(key) && clean(els[i].value)) return clean(els[i].value);
    }
    return '';
  }
  function address(root, shipping) {
    var els = fields(root), primary = [], parts = [], seen = {}, typed = 0;

    function add(v) {
      v = clean(v);
      if (!v) return;
      if (/^[^\s@]+@[^\s@]+\.[^\s@]+$/.test(v)) return;
      if (/^[+]?\d[\d\s().-]{6,}$/.test(v)) return;
      var key = v.toLowerCase();
      if (!seen[key]) { seen[key] = 1; parts.push(v); }
    }

    for (var i = 0; i < els.length; i++) {
      var el = els[i], v = clean(el.value);
      if (!v) continue;
      // Dropdowns (district / thana / state) store codes like "BD-13": use the visible text.
      if (el.tagName === 'SELECT' && el.selectedIndex >= 0 && el.options[el.selectedIndex]) {
        var txt = clean(el.options[el.selectedIndex].text || '');
        if (!txt || /^(select|choose|নির্বাচন)/i.test(txt)) continue;
        v = txt;
      }

      var type = clean(el.type).toLowerCase();
      if (type === 'hidden' || type === 'radio' || type === 'checkbox' || type === 'button' || type === 'submit') continue;

      var k = identity(el);
      var sh = /(shipping|ship)/i.test(k);
      var bi = /(billing|bill)/i.test(k);

      if (shipping && bi && !sh) continue;
      if (!shipping && sh && !bi) continue;

      // Never collect checkout method/payment/product fields as an address.
      if (/(shipping[_-]?method|payment[_-]?method|flat[_-]?rate|local[_-]?pickup|free[_-]?shipping|coupon|product|quantity|variation|add[_-]?to[_-]?cart|order[_-]?total)/i.test(k)) continue;
      if (/(email|e-mail|phone|mobile|telephone|first.?name|last.?name|full.?name|customer.?name|মোবাইল|ফোন)/i.test(k)) continue;

      // Strong match for the real WooCommerce address line fields and for
      // checkout builders that use street-address autocomplete/labels.
      // District/state dropdowns carry autocomplete="address-level1" — they are not the address line.
      var kk = k.replace(/address-level\d/g, ' ');
      var strong = el.tagName !== 'SELECT' && (
        /(billing|shipping)?[_-]?(address[_-]?[12]?|address1|address2|street[_-]?address|street|house[_-]?address|delivery[_-]?address)/i.test(kk)
        || /(^|\s)(address|street address|house address|delivery address)(\s|$)/i.test(kk)
        || /street-address/i.test(clean(el.autocomplete))
        || /ঠিকানা/.test(k));

      if (strong) {
        add(v);
        primary.push(v);
        continue;
      }

      // Secondary location components are included only when they belong to
      // an address field group. This lets the tracker build a useful address
      // when a checkout uses separate city/state/postcode inputs.
      if (/country/i.test(k)) continue;
      if (/(city|state|province|postcode|postal|zip|district|area|thana|upazila|division|village|ward|block|flat|apartment|জেলা|থানা|উপজেলা|এলাকা)/i.test(k)) {
        if (el.tagName !== 'SELECT') typed++;
        add(v);
      }
    }

    // Prefer the actual address line(s). This is the important part: values
    // such as flat_rate:1 / flat_rate:2 can never become an address.
    // A pre-selected district dropdown alone is not an address the customer gave.
    if (!primary.length && !typed) return '';
    // Address line(s) first, then area / city / district so the full address is kept.
    var out = [], oSeen = {};
    primary.concat(parts).forEach(function(v) {
      var key = v.toLowerCase();
      if (oSeen[key]) return;
      // Skip a component already contained in the address line ("Mirpur" inside "House 5, Mirpur").
      for (var j = 0; j < out.length; j++) if (out[j].toLowerCase().indexOf(key) !== -1) return;
      oSeen[key] = 1; out.push(v);
    });
    return out.join(', ');
  }
  function formScore(form) {
    if(!form) return -1;
    var text=((form.className||'')+' '+(form.id||'')+' '+(form.action||'')+' '+(form.getAttribute('data-block-name')||'')+' '+(form.textContent||'')).toLowerCase();
    var s=0;
    if(/checkout|cartflows|woocommerce|billing|shipping|payment|place order|complete order|buy now|confirm order/.test(text)) s+=6;
    if(val(form,[/phone/,/mobile/,/tel/])) s+=5;
    if(val(form,[/email/])) s+=3;
    if(val(form,[/first.?name/,/last.?name/,/full.?name/,/customer.?name/,/^name$/])) s+=2;
    if(fields(form).length>=2) s+=1;
    return s;
  }
  function pageLooksCheckout(){
    var body=(document.body && document.body.innerText || '').toLowerCase();
    var cls=(document.body && document.body.className || '').toLowerCase();
    var path=(window.location && window.location.pathname || '').toLowerCase();
    if(/woocommerce-cart|cart-page|woocommerce-checkout.*/.test(cls) && /woocommerce-cart|cart-page/.test(cls)) return false;
    if(/order-received|thankyou|thank-you|checkout\/order-received/.test(cls+' '+path)) return false;
    if(/cart/.test(path) && !/checkout/.test(path)) return false;
    if(/woocommerce-checkout/.test(cls) || /(^|\/)checkout(?:\/|$)/.test(path)) return true;
    var forms=document.querySelectorAll('form');
    if(!forms.length) return false;
    if(/place order|payment method|billing details|shipping address|payment options|complete order/.test(body)) return true;
    return Array.prototype.some.call(forms,function(f){return formScore(f)>=8;});
  }
  function findForm(target){
    if(target && target.closest){ var f=target.closest('form'); if(f && formScore(f)>=3) return f; }
    if(activeForm && document.documentElement.contains(activeForm)) return activeForm;
    var fs=Array.prototype.slice.call(document.querySelectorAll('form')), best=null, score=2;
    fs.forEach(function(f){var s=formScore(f);if(s>score){score=s;best=f;}});
    return best;
  }
  function context(target){
    var f=findForm(target);
    if(f) { activeForm=f; return f; }
    if(pageLooksCheckout()) return document;
    return null;
  }
  function payload(root){
    if(!root) return null;
    var first=val(root,[/billing[_-]?first.?name/,/first.?name/]);
    var last=val(root,[/billing[_-]?last.?name/,/last.?name/]);
    var full=val(root,[/billing[_-]?full.?name/,/customer[_-]?name/,/full.?name/,/your.?name/,/(^|\s)name(\s|$)/,/নাম/]);
    var a=readAttr()||{};
    return {
      action:'rhr_iot_capture', nonce:RHR_IOT.nonce, visitor_token:VISITOR,
      device_fingerprint:deviceFingerprint(),
      checkout_url:window.location.href,
      name:clean((first+' '+last).trim()||full),
      phone:val(root,[/billing[_-]?phone/,/phone/,/mobile/,/tel/,/মোবাইল|ফোন|নাম্বার|নম্বর/]),
      email:val(root,[/billing[_-]?email/,/email/]),
      billing_address:address(root,false), shipping_address:address(root,true),
      utm_source:a.s||'', utm_medium:a.m||'', utm_campaign:a.c||'', referrer:a.r||'', landing_url:a.l||'', click_ids:a.i||''
    };
  }
  function bnDigits(v){return String(v||'').replace(/[০-৯]/g,function(d){return String('০১২৩৪৫৬৭৮৯'.indexOf(d));});}
  function phoneOk(ph){
    var d=bnDigits(ph).replace(/\D+/g,'');
    if(!RHR_IOT.bdPhoneOnly) return d.length>=8;
    if(d.indexOf('880')===0) d='0'+d.slice(3).replace(/^0+/,'');
    else if(d.length===10 && d.charAt(0)==='1') d='0'+d;
    return /^01[3-9]\d{8}$/.test(d);
  }
  function meaningful(p){return !!(p&&p.phone&&phoneOk(p.phone));}
  var pendingTarget=null, nonceRetried=false;
  function rawPost(data){
    var body=new URLSearchParams();Object.keys(data).forEach(function(k){body.append(k,data[k]);});
    return fetch(RHR_IOT.ajaxUrl,{method:'POST',credentials:'same-origin',keepalive:true,headers:{'Content-Type':'application/x-www-form-urlencoded; charset=UTF-8'},body:body.toString()})
      .then(function(r){return r.json().catch(function(){return {success:false,status:r.status};}).then(function(j){if(j&&typeof j==='object')j._status=r.status;return j;});});
  }
  function refreshNonce(){
    return rawPost({action:'rhr_iot_nonce'}).then(function(r){if(r&&r.success&&r.data&&r.data.nonce){RHR_IOT.nonce=r.data.nonce;return true;}return false;});
  }
  function post(data){
    return rawPost(data).then(function(r){
      if(r&&r._status===403&&!nonceRetried){
        nonceRetried=true;
        return refreshNonce().then(function(ok){if(!ok)return r;data.nonce=RHR_IOT.nonce;return rawPost(data);});
      }
      return r;
    });
  }
  function capture(target){
    if(!RHR_IOT.trackerEnabled && RHR_IOT.trackerEnabled !== undefined) return;
    var root=context(target);if(!root)return;
    var p=payload(root);if(!meaningful(p))return;
    var sig=JSON.stringify(p);
    if(sig===lastSignature)return;
    if(requestInFlight){pendingTarget=target||root;return;}
    requestInFlight=true;
    post(p).then(function(r){if(r&&r.success)lastSignature=sig;}).catch(function(){}).finally(function(){
      requestInFlight=false;
      if(pendingTarget){var t=pendingTarget;pendingTarget=null;scheduleCapture(t,true);}
    });
  }
  var lastTarget=null;
  function scheduleCapture(target, immediate){lastTarget=target;clearTimeout(timer);timer=setTimeout(function(){timer=null;capture(target);},immediate?20:450);}
  // Visitor closes the tab / leaves right after typing: send the latest data immediately.
  function flush(){
    try{
      if(!RHR_IOT.trackerEnabled) return;
      var root=context(lastTarget);if(!root)return;
      var p=payload(root);if(!meaningful(p))return;
      var sig=JSON.stringify(p);if(sig===lastSignature)return;
      clearTimeout(timer);timer=null;
      var body=new URLSearchParams();Object.keys(p).forEach(function(k){body.append(k,p[k]);});
      if(navigator.sendBeacon && navigator.sendBeacon(RHR_IOT.ajaxUrl,new Blob([body.toString()],{type:'application/x-www-form-urlencoded; charset=UTF-8'}))){lastSignature=sig;return;}
      rawPost(p);lastSignature=sig;
    }catch(e){}
  }
  window.addEventListener('pagehide',flush);
  document.addEventListener('visibilitychange',function(){if(document.visibilityState==='hidden')flush();});

  function phoneFromTarget(target){
    var root=context(target); return root ? val(root,[/billing[_-]?phone/,/phone/,/mobile/,/tel/,/মোবাইল|ফোন/]) : '';
  }
  // Repeat-order blocking happens on the server only when the customer clicks
  // the order button (WooCommerce shows the message). Nothing on the page is
  // disabled in advance, so normal orders always go straight to Thank You.

  document.addEventListener('input',function(e){
    if(!e.target || !e.target.matches || !e.target.matches('input,select,textarea'))return;
    var k=identity(e.target);
    if(/email|phone|mobile|tel|name|address|street|city|state|province|postcode|postal|zip|country|district|area|house|road|thana|upazila|division|নাম|মোবাইল|ফোন|ঠিকানা|জেলা|থানা/.test(k)){
      scheduleCapture(e.target,false);
    }
  },true);
  document.addEventListener('change',function(e){scheduleCapture(e.target,true);},true);
  document.addEventListener('focusout',function(e){scheduleCapture(e.target,true);},true);
  // Submitting = the customer is placing the order: never create a lead here.
  document.addEventListener('submit',function(){clearTimeout(timer);timer=null;},true);



  function discover(){var f=findForm();if(f)activeForm=f; return f;}
  discover();
  setTimeout(discover,1000);
  if (window.jQuery) {
    window.jQuery(document.body).on('updated_checkout wc_fragments_refreshed', discover);
    // CartFlows: product option / quantity changed in the checkout -> resend cart with the lead.
    window.jQuery(document.body).on('updated_checkout', function(){ if(lastTarget) { lastSignature=''; scheduleCapture(lastTarget,false); } });
  }
}());
