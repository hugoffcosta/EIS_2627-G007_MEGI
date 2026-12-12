// Shared address preview; the backend independently resolves coordinates before saving.
window.bindCourierBaseCoordinates=function({address,postal,city,latitude,longitude,status}){
    let timer,controller,version=0;
    function schedule(){
        clearTimeout(timer);controller?.abort();const request=++version;
        latitude.value='';longitude.value='';status.textContent='';
        const street=address.value.trim(),code=postal.value.trim();
        if(street.length<3||!/^\d{4}-\d{3}$/.test(code))return;
        status.textContent='Finding address coordinates...';
        timer=setTimeout(async()=>{
            controller=new AbortController();const timeout=setTimeout(()=>controller.abort(),15000);
            try{
                const params=new URLSearchParams({action:'resolve',address:street,postal_code:code,city:city?.value||''});
                const response=await fetch('backend/api/addresses.php?'+params,{cache:'no-store',signal:controller.signal}),data=await response.json();
                if(request!==version)return;
                if(!response.ok||!data.ok||!Number.isFinite(data.base_lat)||!Number.isFinite(data.base_long))throw Error(data.error||'Could not locate this address.');
                latitude.value=data.base_lat.toFixed(6);longitude.value=data.base_long.toFixed(6);
                status.textContent='Coordinates found: '+data.label+'. Used as your base location for delivery priority when you have no active orders.';
            }catch(error){if(request===version)status.textContent='Could not find coordinates. Check the address and postal code, then try again.';}
            finally{clearTimeout(timeout);}
        },600);
    }
    for(const field of [address,postal,city].filter(Boolean)){field.addEventListener('input',schedule);field.addEventListener('change',schedule);}
    return {refresh:schedule};
};
document.addEventListener('DOMContentLoaded',()=>{
    const latitude=document.getElementById('courier-base-latitude');if(!latitude)return;
    window.bindCourierBaseCoordinates({address:document.getElementById('address'),postal:document.getElementById('postal-code'),city:document.getElementById('city'),latitude,longitude:document.getElementById('courier-base-longitude'),status:document.getElementById('courier-base-location-status')});
});
