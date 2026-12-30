const fs=require('node:fs'),vm=require('node:vm'),assert=require('node:assert/strict');
const code=fs.readFileSync('js/shop-checkout.js','utf8');
(async()=>{
 const nodes={};
 const node=id=>nodes[id]??(nodes[id]={hidden:false,disabled:false,dataset:{},textContent:'',handlers:{},remove(){},focus(){},addEventListener(type,fn){this.handlers[type]=fn;}});
 Object.assign(node('shop-checkout').dataset,{stripePublishableKey:'pk_test',checkoutClientSecret:'cs_test',podShipping:'1',quoteCsrf:'csrf'});
 let mounted=false,confirmed=false,mountCount=0;
 const value={name:'Test User',address:{line1:'Example Street',city:'Durango',state:'CO',postal_code:'81301',country:'US'}};
 const address={mount(){mounted=true;mountCount++;},unmount(){mounted=false;},on(){},async getValue(){assert(mounted,'Address read while unmounted');return {complete:true,value};}};
 const actions={
    getSession:()=>({id:'cs_test',total:{total:{amount:'$25.09'}}}),
    runServerUpdate:async cb=>await cb(),
    confirm:async(options)=>{assert.equal(options.phoneNumber,'+12025550100');assert(!mounted,'Server-only shipping address must be unmounted before confirm');confirmed=true;return {type:'error',error:{message:'Mock declined card'}};}
 };
 const checkout={loadActions:async()=>({type:'success',actions}),createShippingAddressElement:()=>address,createContactDetailsElement:()=>({mount(){}}),createPaymentElement:()=>({mount(){}})};
 const context={document:{getElementById:node,documentElement:{dataset:{theme:'dark'}}},
 window:{matchMedia:()=>({matches:true}),getComputedStyle:()=>({getPropertyValue:()=>''})},
 Stripe:()=>({initCheckoutElementsSdk:()=>checkout}),fetch:async()=>({json:async()=>({type:'object',value:{succeeded:true,amount_cents:509,provider_count:1}})}),console};
 vm.runInNewContext(code,context);
 await new Promise(r=>setImmediate(r));
 await node('pod-quote').handlers.click();
 assert.equal(mounted,false);assert.equal(node('pod-pay').disabled,false);
 assert(node('pod-confirmed-address').textContent.includes('81301'));
 node('pod-phone').value='';
 await node('pod-checkout-form').handlers.submit({preventDefault(){}});
 assert(!confirmed,'Missing delivery phone must not confirm');
 node('pod-phone').value='+12025550100';
 await node('pod-checkout-form').handlers.submit({preventDefault(){}});
 assert(confirmed);assert.equal(node('pod-pay').disabled,false,'Declined payment can retry locked address');
 node('pod-edit-address').handlers.click();
 assert(mounted);assert.equal(mountCount,2);assert(node('pod-pay').disabled,'Changing address requires a new quote');
 confirmed=false;await node('pod-checkout-form').handlers.submit({preventDefault(){}});assert(!confirmed);
 await node('pod-quote').handlers.click();assert(!mounted);
 console.log('Stripe server-owned address unmount and edit tests passed.');
})().catch(e=>{console.error(e);process.exitCode=1;});
