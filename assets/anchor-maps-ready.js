/**
 * window.anchorMapsReady( callback ): runs the callback once Google Maps can be used.
 *
 * Script order is not enough: Anchor Compliance holds the Maps script back until the visitor's consent is
 * known, so it can arrive long after the script that depends on it has run. Never runs if Maps never loads.
 */
(function(){
  if(window.anchorMapsReady){ return; }
  var waiting = [];

  function available(){ return !!(window.google && window.google.maps && window.google.maps.Map); }

  // A script's load event does not bubble, but the document sees it while capturing.
  function onLoad(e){
    if(!e.target || e.target.nodeName !== 'SCRIPT' || !available()){ return; }
    document.removeEventListener('load', onLoad, true);
    waiting.splice(0).forEach(function(callback){ callback(); });
  }

  window.anchorMapsReady = function(callback){
    if(available()){ callback(); return; }
    if(!waiting.length){ document.addEventListener('load', onLoad, true); }
    waiting.push(callback);
  };
})();
