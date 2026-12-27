/* Lifetime for the seasonal Place map, explorer and report. Other pages
 * using the shared map modules do not initialize this scope. */
(() => {
    'use strict';
    function create(restoringView = false) {
        const controller = new AbortController();
        const cleanups = [];
        const {signal} = controller;
        return {
            signal, restoringView,
            cleanup(fn) { cleanups.push(fn); },
            listen(target, type, callback, options) {
                const guarded = event => { if (!signal.aborted) callback.call(target, event); };
                target.addEventListener(type, guarded, options);
                cleanups.push(() => target.removeEventListener(type, guarded, options));
            },
            observe(callback) {
                const observer = new MutationObserver((...args) => {
                    if (!signal.aborted) callback(...args);
                });
                cleanups.push(() => observer.disconnect());
                return observer;
            },
            interval(callback, delay) {
                const timer = window.setInterval(() => { if (!signal.aborted) callback(); }, delay);
                cleanups.push(() => window.clearInterval(timer));
                return timer;
            },
            fetch(input, options = {}) {
                const local = options.signal;
                // Preserve an individual request's cancellation as well.
                const child = new AbortController();
                const cancel = () => child.abort();
                if (signal.aborted || local?.aborted) cancel();
                signal.addEventListener('abort', cancel, {once:true});
                local?.addEventListener('abort', cancel, {once:true});
                return window.fetch(input, {...options, signal:child.signal});
            },
            dispose() {
                controller.abort();
                cleanups.splice(0).reverse().forEach(fn => { try { fn(); } catch (error) { console.warn(error); } });
            }
        };
    }
    const initializers = new Map();
    window.LlamaScoutSeasonScope = {current:create(),
        register(name, initialize) { initializers.set(name,initialize); },
        initialize(name) {
            const init=initializers.get(name);
            if (!init) return false;
            init();
            return true;
        },
        reset(restoringView) {
        this.current.dispose();
        this.current = create(restoringView);
        return this.current;
    }};
})();
