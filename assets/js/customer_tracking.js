/* Poll one fixed booking. Server epochs + monotonic elapsed time drive freshness. */
window.FixItCustomerTracking = (() => {
  const instances = new Map();
  function start(options) {
    const config=Object.freeze({...options});
    if (instances.has(config.bookingId)) return instances.get(config.bookingId);
    const doc=typeof document==='undefined'?null:document;
    const now=()=>typeof performance==='undefined'?Date.now():performance.now();
    const interval=Math.max(10000,Number(config.intervalMs)||10000);
    let stopped=false, generation=0, locationBusy=false, statusBusy=false;
    let locationTimer, statusTimer, expiryTimer, reloadTimer, locationRequest, statusRequest;
    let locationFailures=0, statusFailures=0, state='waiting', note='', metadata=null, freshUntil=0;
    const visible=()=>!doc?.hidden, online=()=>navigator.onLine!==false;
    function render() {
      const details={...metadata,age_ms:metadata?Math.max(0,metadata.initialAge+now()-metadata.observed):null,message:note,statusError:statusFailures>0};
      config.onState?.(state,details);
      if(config.retryElement)config.retryElement.disabled=stopped||locationBusy;
    }
    function clearTimers() { clearTimeout(locationTimer);clearTimeout(statusTimer);clearTimeout(expiryTimer); }
    function invalidate() { generation++;clearTimers();locationRequest?.abort();statusRequest?.abort(); }
    function stop(message='Tracking ended',reload=false) {
      if(stopped)return;stopped=true;invalidate();clearInterval(heartbeat);state='ended';note=message;render();
      if(reload)reloadTimer=setTimeout(()=>config.reload?.(),2000);
    }
    function unavailable(message) { state='unavailable';note=message;clearTimeout(expiryTimer);render(); }
    function scheduleLocation() { clearTimeout(locationTimer);if(!stopped&&visible()&&online())locationTimer=setTimeout(pollLocation,Math.min(interval*2**locationFailures,60000)); }
    function scheduleStatus() { clearTimeout(statusTimer);if(!stopped&&visible()&&online())statusTimer=setTimeout(pollStatus,Math.min(15000*2**statusFailures,60000)); }
    async function request(url,kind,attempt) {
      const controller=new AbortController();if(kind==='location')locationRequest=controller;else statusRequest=controller;
      let timeout,onAbort;
      try {
        const aborted=new Promise((resolve,reject)=>{
          onAbort=()=>reject(Object.assign(Error('Tracking request timed out.'),{cancelled:stopped||attempt!==generation}));
          controller.signal.addEventListener('abort',onAbort,{once:true});timeout=setTimeout(()=>controller.abort(),12000);
        });
        const network=fetch(url,{cache:'no-store',signal:controller.signal}).then(async response=>{
          if(response.status===401||response.status===403)return{revoked:true};
          let data;try{data=await response.json();}catch{throw Error('Tracking response unavailable.');}
          if(!response.ok||!data.success)throw Error('Tracking service unavailable.');return data;
        });
        return await Promise.race([network,aborted]);
      } finally {
        clearTimeout(timeout);controller.signal.removeEventListener('abort',onAbort);
        if(kind==='location'&&locationRequest===controller)locationRequest=null;
        if(kind==='status'&&statusRequest===controller)statusRequest=null;
      }
    }
    function acceptLocation(data,roundTrip) {
      if(data.state==='tracking_ended'){stop('Tracking ended for this booking.',true);return;}
      if(data.state!=='live') {
        clearTimeout(expiryTimer);
        const receipt=Date.parse(data.updated_at);
        if(Number.isFinite(receipt)&&Number.isFinite(data.server_time_ms))metadata={updated_at:data.updated_at,accuracy_m:null,initialAge:Math.max(0,data.server_time_ms-receipt+roundTrip),observed:now()};
        if(data.state==='waiting_for_location'){state='waiting';note='Waiting for the worker’s first fresh location.';}
        else {state='stale';note=data.label||'Location outdated or temporarily unavailable.';}
        render();return;
      }
      const values=[data.lat,data.lng,data.accuracy_m,data.server_time_ms,data.received_at_ms,data.fix_timestamp_ms,data.valid_until_ms];
      if(data.booking_id!==config.bookingId||data.travel_started_at_ms!==config.travelSessionMs||!values.every(Number.isFinite)
        ||Math.abs(data.lat)>90||Math.abs(data.lng)>180||data.accuracy_m<=0||data.accuracy_m>(config.maxAccuracy||50)
        ||data.fix_timestamp_ms<config.travelSessionMs||data.fix_timestamp_ms>data.server_time_ms||data.received_at_ms>data.server_time_ms) {
        unavailable('Location response could not be verified. Retrying for this booking.');return;
      }
      const expires=Math.min(data.valid_until_ms,data.fix_timestamp_ms+60000,data.received_at_ms+60000);
      const remaining=expires-data.server_time_ms-roundTrip;
      metadata={updated_at:data.updated_at,accuracy_m:data.accuracy_m,initialAge:data.server_time_ms-data.received_at_ms+roundTrip,observed:now()};
      clearTimeout(expiryTimer);
      if(remaining<=0){state='stale';note='Location outdated. Waiting for a fresh GPS update.';render();return;}
      freshUntil=now()+remaining;state='live';note='';config.onLocation?.(data);render();
      expiryTimer=setTimeout(()=>{if(!stopped&&state==='live'){state='stale';note='Location outdated. The worker’s browser may be inactive or offline.';render();}},remaining);
    }
    async function pollLocation() {
      if(stopped||locationBusy||!visible()||!online())return;
      clearTimeout(locationTimer);locationBusy=true;const attempt=generation,started=now();render();
      try {
        const data=await request(config.endpoint+'?booking_id='+config.bookingId,'location',attempt);
        if(stopped||attempt!==generation||!visible())return;
        if(data.revoked){stop('Tracking authorization ended. Sign in again if needed.');return;}
        locationFailures=0;acceptLocation(data,now()-started);
      } catch(error) {
        if(stopped||attempt!==generation||error.cancelled)return;
        locationFailures=Math.min(locationFailures+1,6);unavailable('Location connection interrupted. Retrying automatically; updates may be delayed.');
      } finally {locationBusy=false;if(attempt===generation){render();scheduleLocation();}}
    }
    async function pollStatus() {
      if(stopped||statusBusy||!visible()||!online())return;
      clearTimeout(statusTimer);statusBusy=true;const attempt=generation;
      try {
        const data=await request(config.statusEndpoint+'?id='+config.bookingId,'status',attempt);
        if(stopped||attempt!==generation||!visible())return;
        if(data.revoked){stop('Tracking authorization ended.');return;}
        statusFailures=0;
        if(data.status!==config.bookingStatus||!data.travel_started_at||data.travel_started_at_ms!==config.travelSessionMs){stop('Tracking ended for this booking.',true);return;}
        if(data.arrival_request_state!==config.requestState){stop('Refreshing this booking’s confirmation request.');config.reload?.();return;}
        render();
      }catch(error){if(!stopped&&attempt===generation&&!error.cancelled){statusFailures=Math.min(statusFailures+1,6);render();}}
      finally{statusBusy=false;if(attempt===generation)scheduleStatus();}
    }
    function pause(message) { invalidate();unavailable(message); }
    function refresh() {
      if(stopped||locationBusy||statusBusy)return false;
      locationFailures=0;statusFailures=0;
      if(!visible()||!online()){pause(!visible()?'Tracking paused while this tab is hidden.':'Offline. Tracking will resume when connected.');return false;}
      clearTimeout(locationTimer);clearTimeout(statusTimer);locationTimer=setTimeout(pollLocation,0);statusTimer=setTimeout(pollStatus,0);return true;
    }
    const heartbeat=setInterval(()=>{if(stopped)return;if(state==='live'&&now()>=freshUntil){state='stale';note='Location outdated. Waiting for a fresh GPS update.';}render();},5000);
    const control=Object.freeze({refresh,stop,isStopped:()=>stopped});instances.set(config.bookingId,control);
    config.retryElement?.addEventListener('click',refresh);
    doc?.addEventListener('visibilitychange',()=>{if(stopped)return;if(!visible())pause('Tracking paused while this tab is hidden.');else setTimeout(refresh,0);});
    window.addEventListener('offline',()=>{if(!stopped)pause('Offline. Tracking will resume when connected.');});
    window.addEventListener('online',()=>{if(!stopped)setTimeout(refresh,0);});
    window.addEventListener('pagehide',()=>{stop('Tracking paused after leaving this page.');clearInterval(heartbeat);clearTimeout(reloadTimer);},{once:true});
    window.addEventListener('pageshow',event=>{if(event.persisted)config.reload?.();});
    render();if(visible()&&online()){pollLocation();statusTimer=setTimeout(pollStatus,8000);}else pause(!visible()?'Return to this booking tab to load tracking.':'Offline. Waiting for a connection.');
    return control;
  }
  return {start};
})();
