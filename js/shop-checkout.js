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

    const themeQuery=window.matchMedia('(prefers-color-scheme: dark)');
    const checkoutAppearance=()=>{
        const rootElement=document.documentElement;
        const setting=rootElement.dataset.theme;
        const dark=setting==='dark'||(setting!=='light'&&themeQuery.matches);
        const css=window.getComputedStyle(rootElement);
        const color=(name,fallback)=> {
            const value=css.getPropertyValue(name).trim();
            return /^#[0-9a-f]{3,8}$/i.test(value)?value:fallback;
        };
        return {
            theme:dark?'night':'stripe',
            variables:{
                colorBackground:color('--surface',dark?'#222222':'#ffffff'),
                colorText:color('--text',dark?'#f4f4f4':'#1f1f1f'),
                colorTextSecondary:color('--text-muted',dark?'#bbbbbb':'#666666'),
                colorTextPlaceholder:dark?'#c2c2c2':'#6a6a6a',
                colorPrimary:dark?'#a1d6ab':'#28643c',
                colorDanger:dark?'#ff9b9b':'#b42318',
                borderRadius:'8px'
            }
        };
    };

    const mountPod=async(stripe)=>{
        const checkout=stripe.initCheckoutElementsSdk({clientSecret:Promise.resolve(secret),elementsOptions:{appearance:checkoutAppearance()}});
        const loaded=await checkout.loadActions();
        if(loaded.type!=='success') throw new Error('Secure checkout unavailable.');
        const actions=loaded.actions;
        const updateAppearance=()=>{try{Promise.resolve(checkout.changeAppearance(checkoutAppearance())).catch(()=>{});}catch{}};
        if(typeof checkout.changeAppearance==='function'){
            new MutationObserver(updateAppearance).observe(document.documentElement,{attributes:true,attributeFilter:['data-theme']});
            themeQuery.addEventListener('change',updateAppearance);
        }
        const form=document.getElementById('pod-checkout-form');
        const quoteButton=document.getElementById('pod-quote');
        const payButton=document.getElementById('pod-pay');
        const editButton=document.getElementById('pod-edit-address');
        const addressDisplay=document.getElementById('pod-confirmed-address');
        const addressContainer=document.getElementById('pod-address');
        const phoneInput=document.getElementById('pod-phone');
        const summary=document.getElementById('pod-shipping-summary');
        const total=document.getElementById('pod-total');
        const problem=document.getElementById('pod-error');
        const address=checkout.createShippingAddressElement();
        checkout.createContactDetailsElement().mount('#pod-contact');
        address.mount('#pod-address');
        checkout.createPaymentElement().mount('#pod-payment');
        let quoted=false, busy=false, confirmedAddress=null, addressMounted=true;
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
            if(addressMounted && (!event.complete || fingerprint(event.value)!==confirmedAddress)) invalidate();
        });
        quoteButton.addEventListener('click',async()=>{
            if(busy||!addressMounted)return;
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
                // Stripe server_only requires the shipping address Element
                // to be detached before confirm(). Keep the accepted address
                // visible, while editing always requires a new quote.
                confirmedAddress=requested;
                addressMounted=false;
                try { address.unmount(); } catch(e) { addressMounted=true; throw e; }
                addressContainer.hidden=true;
                quoteButton.hidden=true;
                const a=latest.value.address;
                addressDisplay.textContent=[latest.value.name,a.line1,a.line2,[a.city,a.state,a.postal_code].filter(Boolean).join(' '),a.country].filter(Boolean).join(', ');
                addressDisplay.hidden=false;
                editButton.hidden=false;
                quoted=true;
                const price=new Intl.NumberFormat('en-US',{style:'currency',currency:'USD'}).format(responseData.value.amount_cents/100);
                summary.textContent='Standard shipping: '+price+(responseData.value.provider_count>1?' (multiple packages)':'');
                refreshTotal();payButton.disabled=false;
            }catch(e){invalidate();error(e?.message||'Could not calculate shipping.');}
            finally{busy=false;quoteButton.disabled=false;}
        });
        editButton.addEventListener('click',()=>{
            if(busy||addressMounted)return;
            invalidate();error('');
            addressDisplay.hidden=true;editButton.hidden=true;
            quoteButton.hidden=false;addressContainer.hidden=false;
            addressMounted=true;
            address.mount('#pod-address');
        });
        form.addEventListener('submit',async(event)=>{
            event.preventDefault();
            if(!quoted||busy||addressMounted||!confirmedAddress)return;
            const phoneNumber=phoneInput.value.trim();
            if(!phoneNumber){error('Enter a delivery phone number.');phoneInput.focus();return;}
            busy=true;payButton.disabled=true;quoteButton.disabled=true;editButton.disabled=true;error('');
            try{
                refreshTotal();
                const result=await actions.confirm({phoneNumber});
                if(result?.type==='error') throw new Error(result.error?.message||'Payment could not be confirmed.');
            }catch(e){error(e?.message||'Payment could not be confirmed.');busy=false;payButton.disabled=!quoted;quoteButton.disabled=false;editButton.disabled=false;}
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
