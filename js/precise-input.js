/* Native numeric/time inputs with a stable submitted value for special choices. */
(() => {
    'use strict';
    if (window.LlamaPreciseInput) return;
    const native = Object.getOwnPropertyDescriptor(HTMLInputElement.prototype,'value');
    const initialized = new WeakSet();
    const initialize = root => {
        if (initialized.has(root)) return;
        const input = root.querySelector('[data-precise-value]');
        const mode = root.querySelector('[data-precise-mode]');
        if (!input || !mode) return;
        initialized.add(root);
        const kind = root.dataset.preciseControl;
        const number = root.querySelector('[data-precise-number]');
        if (number && root.dataset.preciseKey==='stay_limit_days') {
            const nights='__nights_unit__';
            let labels={};try {labels=JSON.parse(root.dataset.preciseLabels||'{}');} catch (_) {}
            const set=raw=>{
                let value=String(raw??'');
                if (['__llama_unknown__','__llama_unanswered__','unknown'].includes(value.toLowerCase())) value='';
                const night=value.match(/^([1-9][0-9]*) nights?$/);
                const numeric=night||!value||/^\\d+$/.test(value);
                for (const opt of mode.querySelectorAll('[data-precise-recorded]')) if (opt.value!==value) opt.remove();
                if (!numeric&&![...mode.options].some(opt=>opt.value===value)) {
                    const opt=new Option(labels[value]||'Recorded: '+value,value);opt.dataset.preciseRecorded='';mode.append(opt);
                }
                mode.value=night?nights:numeric?'':value;
                number.value=night?night[1]:numeric?value:'';
                number.hidden=!numeric;number.disabled=!numeric;
                native.set.call(input,night?night[1]+' nights':value);
            };
            Object.defineProperty(input,'value',{configurable:true,get(){return native.get.call(this);},set});
            const update=()=>{
                const numeric=mode.value===''||mode.value===nights;
                number.hidden=!numeric;number.disabled=!numeric;
                native.set.call(input,numeric?(number.value?(number.value+(mode.value===nights?' nights':'')):''):mode.value);
                input.dispatchEvent(new Event('input',{bubbles:true}));
                input.dispatchEvent(new Event('change',{bubbles:true}));
            };
            number.addEventListener('input',update);
            mode.addEventListener('change',update);
            set(native.get.call(input));
            return;
        }
        let labels = {};
        try { labels = JSON.parse(root.dataset.preciseLabels || '{}'); } catch (_) {}
        const set = raw => {
            let value = String(raw ?? '');
            if (['__llama_unknown__','__llama_unanswered__','unknown'].includes(value.toLowerCase())) value = '';
            if (kind === 'time' && ['approach_gate_opens','approach_gate_closes'].includes(root.dataset.preciseKey)
                && /^(?:[0-9]|1[0-9]|2[0-3])$/.test(value)) value = value.padStart(2,'0') + ':00';
            if (kind === 'number' && /^(\d+(?:\.\d+)?) miles?$/.test(value)) value = value.replace(/ miles?$/,'');
            const isNative = !value || (kind === 'number'
                ? /^-?(?:\d+(?:\.\d*)?|\.\d+)(?:e[+-]?\d+)?$/i.test(value)
                : /^\d{2}:\d{2}(?::\d{2})?$/.test(value));
            for (const opt of mode.querySelectorAll('[data-precise-recorded]')) {
                if (opt.value !== value) opt.remove();
            }
            if (!isNative && ![...mode.options].some(opt => opt.value === value)) {
                const opt = new Option(labels[value] || 'Recorded: ' + value,value);
                opt.dataset.preciseRecorded = '';
                mode.append(opt);
            }
            input.type = isNative ? kind : 'text';
            input.hidden = !isNative;
            input.readOnly = !isNative;
            input.style.display = isNative ? '' : 'none';
            native.set.call(input,value);
            mode.value = isNative ? '' : value;
            mode.hidden = mode.options.length === 1 && root.dataset.preciseShowUnit !== '1';
            mode.style.display = mode.hidden ? 'none' : '';
        };
        // Existing draft recovery and admin hydrators assign .value. Keep the
        // interception local to these inputs, not the native prototype.
        Object.defineProperty(input,'value',{
            configurable:true,
            get() { return native.get.call(this); },
            set(value) { set(value); },
        });
        mode.addEventListener('change',() => {
            set(mode.value);
            input.dispatchEvent(new Event('input',{bubbles:true}));
            input.dispatchEvent(new Event('change',{bubbles:true}));
        });
        set(native.get.call(input));
    };
    const scan = node => {
        if (!(node instanceof Element)) return;
        if (node.matches('[data-precise-control]')) initialize(node);
        node.querySelectorAll('[data-precise-control]').forEach(initialize);
    };
    window.LlamaPreciseInput = {set(root,value) {
        initialize(root);
        root.querySelector('[data-precise-value]').value = value;
    }};
    scan(document.documentElement);
    new MutationObserver(records => {
        for (const record of records) for (const node of record.addedNodes) scan(node);
    }).observe(document.documentElement,{childList:true,subtree:true});
})();
