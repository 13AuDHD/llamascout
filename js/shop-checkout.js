(() => {
    'use strict';
    const root=document.getElementById('shop-checkout');
    const mount=document.getElementById('stripe-shop-checkout');
    if (!root || !mount) return;
    const key=root.dataset.stripePublishableKey || '';
    const secret=root.dataset.checkoutClientSecret || '';
    const loading=document.getElementById('shop-checkout-loading');
    const errorBox=document.getElementById('shop-checkout-mount-error');
    const showError=()=>{if(loading)loading.hidden=true;if(errorBox)errorBox.hidden=false;};
    if(!key||!secret||typeof Stripe!=='function'){showError();return;}

    const mountPod=async(stripe)=>{
        const checkout=stripe.initCheckoutElementsSdk({clientSecret:Promise.resolve(secret)});
        const loaded=await checkout.loadActions();
        if(loaded.type!=='success') throw new Error('Secure checkout unavailable.');
        const actions=loaded.actions;
        const form=document.getElementById('pod-checkout-form');
        const quoteButton=document.getElementById('pod-quote');
        const payButton=document.getElementById('pod-pay');
        const summary=document.getElementById('pod-shipping-summary');
        const total=document.getElementById('pod-total');
        const problem=document.getElementById('pod-error');
        const address=checkout.createShippingAddressElement();
        checkout.createContactDetailsElement().mount('#pod-contact');
        address.mount('#pod-address');
        checkout.createPaymentElement().mount('#pod-payment');
        let quoted=false, busy=false, confirmedAddress=null;
        const error=(message)=>{problem.textContent=message;problem.hidden=!message;};
        const refreshTotal=()=>{
            const amount=actions.getSession().total.total.amount;
            total.textContent=quoted?'Order total: '+amount:'';
            payButton.textContent=quoted?'Pay '+amount:'Pay';
        };
        const invalidate=()=>{quoted=false;confirmedAddress=null;payButton.disabled=true;summary.textContent='';refreshTotal();};
        const fingerprint=(value)=>JSON.stringify([value?.name||'',value?.phone||'',...['line1','line2','city','state','postal_code','country'].map(k=>value?.address?.[k]||'')]);
        // Every change invalidates the displayed quote. Payment always needs
        // the latest completed address to match the server-accepted address.
        address.on('change',event=>{
            if(!event.complete || fingerprint(event.value)!==confirmedAddress) invalidate();
        });
        quoteButton.addEventListener('click',async()=>{
            if(busy)return;
            invalidate();error('');
            const result=await address.getValue();
            if(!result.complete){error('Complete your delivery address first.');return;}
            const requested=fingerprint(result.value);
            busy=true;quoteButton.disabled=true;summary.textContent='Calculating shipping…';
            try{
                let responseData;
                const res=await actions.runServerUpdate(async()=>{
                    const response=await fetch('/checkout-shipping-quote.php',{
                        method:'POST',credentials:'same-origin',headers:{'Content-Type':'application/json'},
                        body:JSON.stringify({checkout_session_id:actions.getSession().id,shipping_details:result.value,csrf:root.dataset.quoteCsrf})
                    });
                    responseData=await response.json();
                    return responseData;
                });
                if(res?.type==='error'||responseData?.value?.succeeded!==true)
                    throw new Error(responseData?.message||'Shipping could not be calculated.');
                const latest=await address.getValue();
                if(!latest.complete||fingerprint(latest.value)!==requested) throw new Error('Your address changed. Calculate shipping again.');
                confirmedAddress=requested;quoted=true;
                const price=new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'}).format(responseData.value.amount_cents/100);
                summary.textContent='Standard shipping: '+price+(responseData.value.provider_count>1?' (multiple packages)':'');
                refreshTotal();payButton.disabled=false;
            }catch(e){invalidate();error(e?.message||'Could not calculate shipping.');}
            finally{busy=false;quoteButton.disabled=false;}
        });
        form.addEventListener('submit',async(event)=>{
            event.preventDefault();
            if(!quoted||busy)return;
            const latest=await address.getValue();
            if(!latest.complete||fingerprint(latest.value)!==confirmedAddress){invalidate();error('Calculate shipping for the current delivery address.');return;}
            busy=true;payButton.disabled=true;quoteButton.disabled=true;error('');
            try{
                refreshTotal();
                const result=await actions.confirm();
                if(result?.type==='error') throw new Error(result.error?.message||'Payment could not be confirmed.');
            }catch(e){error(e?.message||'Payment could not be confirmed.');busy=false;payButton.disabled=!quoted;quoteButton.disabled=false;}
        });
        loading?.remove();form.hidden=false;mount.hidden=true;
    };
    (async()=>{
        try{
            const stripe=Stripe(key);
            if(root.dataset.podShipping==='1'){await mountPod(stripe);return;}
            const checkout=await stripe.createEmbeddedCheckoutPage({fetchClientSecret:async()=>secret});
            loading?.remove();checkout.mount('#stripe-shop-checkout');
        }catch(e){console.error('Llama Scout Shop Checkout:',e);showError();}
    })();
})();
