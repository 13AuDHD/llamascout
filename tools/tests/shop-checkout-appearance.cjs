const fs=require('node:fs');
const vm=require('node:vm');
const assert=require('node:assert/strict');
const code=fs.readFileSync('js/shop-checkout.js','utf8');
async function verify(theme,systemDark,vars,expected){
    let options;
    const elements={};
    const node=(id)=>elements[id]??(elements[id]={dataset:{},hidden:false});
    Object.assign(node('shop-checkout').dataset,{stripePublishableKey:'pk_test',checkoutClientSecret:'cs_test',podShipping:'1'});
    const context={document:{getElementById:node,documentElement:{dataset:{theme}}},
        window:{matchMedia:()=>({matches:systemDark}),getComputedStyle:()=>({getPropertyValue:n=>vars[n]??''})},
        Stripe:()=>({initCheckoutElementsSdk:o=>{options=o;return {loadActions:async()=>({type:'error'})};}}),
        console:{error:()=>{}}};
    vm.runInNewContext(code,context);
    await new Promise(r=>setImmediate(r));
    assert.equal(options.elementsOptions.appearance.theme,expected);
    assert.equal(options.elementsOptions.appearance.variables.colorText,vars['--text']||(expected==='night'?'#f4f4f4':'#1f1f1f'));
    assert.equal(options.elementsOptions.appearance.variables.colorBackground,vars['--surface']||(expected==='night'?'#222222':'#ffffff'));
}
(async()=>{
    await verify('dark',false,{'--surface':'#222222','--text':'#f4f4f4'},'night');
    await verify('light',true,{'--surface':'#f5f5f5','--text':'#1f1f1f'},'stripe');
    await verify('system',true,{},'night');
    await verify('system',false,{},'stripe');
    console.log('Stripe checkout appearance tests passed.');
})().catch(e=>{console.error(e);process.exitCode=1;});
