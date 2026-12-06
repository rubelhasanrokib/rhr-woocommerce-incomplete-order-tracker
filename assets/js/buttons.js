(function(){
  'use strict';
  function moveToBody(){
    document.querySelectorAll('.rhr-iot-float').forEach(function(el){
      if(document.body && el.parentNode !== document.body) document.body.appendChild(el);
      var side=el.getAttribute('data-rhr-position');
      if(side==='left'){el.style.setProperty('left','18px','important');el.style.setProperty('right','auto','important');}
      if(side==='right'){el.style.setProperty('right','18px','important');el.style.setProperty('left','auto','important');}
      el.style.setProperty('position','fixed','important');
      el.style.setProperty('z-index','2147483647','important');
    });
  }
  function init(){
    moveToBody();
    document.querySelectorAll('.rhr-iot-vibrate').forEach(function(el){
      if(el.getAttribute('data-rhr-animation-ready')==='1') return;
      el.setAttribute('data-rhr-animation-ready','1');
      var delay=parseFloat(el.style.getPropertyValue('--rhr-delay'))||8;
      function pulse(){
        el.classList.remove('rhr-iot-pulse');
        void el.offsetWidth;
        el.classList.add('rhr-iot-pulse');
        window.setTimeout(function(){el.classList.remove('rhr-iot-pulse');},1400);
      }
      window.setTimeout(pulse,700);
      window.setInterval(pulse,Math.max(2,delay)*1000);
    });
  }
  if(document.readyState==='loading') document.addEventListener('DOMContentLoaded',init); else init();
  if(window.MutationObserver&&document.body){new MutationObserver(function(){moveToBody();}).observe(document.body,{childList:true,subtree:true});}
})();
