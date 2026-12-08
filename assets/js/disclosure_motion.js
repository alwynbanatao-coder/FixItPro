// Short, interruptible height transitions for occasional disclosures.
(function () {
    const pending = new WeakMap();

    function setPanelOpen(panel, open, onFinish, instant = false) {
        if (!panel) return;
        if (instant) {
            cancelPanel(panel);
            panel.hidden = !open;
            panel.style.removeProperty('height');
            panel.style.removeProperty('opacity');
            onFinish?.();
            return;
        }
        const previous = pending.get(panel);
        if (previous) {
            cancelAnimationFrame(previous.frame);
            clearTimeout(previous.timer);
            panel.removeEventListener('transitionend', previous.handler);
        }

        const wasHidden = panel.hidden;
        const startHeight = wasHidden ? 0 : panel.getBoundingClientRect().height;
        const startOpacity = wasHidden ? 0 : Number.parseFloat(getComputedStyle(panel).opacity) || 0;
        if (open) panel.hidden = false;
        panel.classList.add('motion-disclosure-shell');
        panel.style.transition = 'none';
        panel.style.height = 'auto';
        const fullHeight = panel.getBoundingClientRect().height;
        panel.style.height = `${startHeight}px`;
        panel.style.opacity = String(startOpacity);
        panel.offsetHeight; // Commit the measured start before retargeting.
        panel.style.removeProperty('transition');

        const reduced = matchMedia('(prefers-reduced-motion: reduce)').matches;
        const finish = () => {
            const current = pending.get(panel);
            if (current !== state) return;
            clearTimeout(state.timer);
            panel.removeEventListener('transitionend', state.handler);
            pending.delete(panel);
            panel.hidden = !open;
            panel.style.removeProperty('height');
            panel.style.removeProperty('opacity');
            onFinish?.();
        };
        const state = {
            frame: 0,
            timer: 0,
            handler(event) {
                if (event.target === panel && event.propertyName === (reduced ? 'opacity' : 'height')) finish();
            },
        };
        pending.set(panel, state);
        panel.addEventListener('transitionend', state.handler);
        state.frame = requestAnimationFrame(() => {
            panel.style.height = open ? `${fullHeight}px` : '0px';
            panel.style.opacity = open ? '1' : '0';
        });
        state.timer = setTimeout(finish, reduced ? 140 : 250);
    }

    function cancelPanel(panel) {
        const state = panel && pending.get(panel);
        if (!state) return;
        cancelAnimationFrame(state.frame);
        clearTimeout(state.timer);
        panel.removeEventListener('transitionend', state.handler);
        pending.delete(panel);
    }

    function enhanceDetails(root) {
        const cleanups = [];
        root?.querySelectorAll('details[data-motion-disclosure]').forEach(details => {
            const summary = details.querySelector(':scope > summary');
            const panel = details.querySelector(':scope > .motion-disclosure-shell');
            if (!summary || !panel) return;
            details.dataset.motionOpen = String(details.open);
            panel.hidden = !details.open;
            const onClick = event => {
                event.preventDefault();
                const open = details.dataset.motionOpen !== 'true';
                details.dataset.motionOpen = String(open);
                if (open) details.open = true;
                setPanelOpen(panel, open, () => {
                    if (!open && details.dataset.motionOpen === 'false') details.open = false;
                }, event.detail === 0);
            };
            summary.addEventListener('click', onClick);
            cleanups.push(() => {
                summary.removeEventListener('click', onClick);
                cancelPanel(panel);
            });
        });
        return () => cleanups.forEach(cleanup => cleanup());
    }

    window.FixItDisclosureMotion = { setPanelOpen, cancelPanel, enhanceDetails };
})();
