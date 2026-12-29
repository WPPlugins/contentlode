(() => {
    'use strict';
    const cfg = window.clodeWizard,
        d = document.getElementById('clode-wizard');
    if (!cfg || !d || typeof d.showModal !== 'function') return;
    const body = d.querySelector('.cw-body'),
        foot = d.querySelector('.cw-foot'),
        error = d.querySelector('.cw-error'),
        bar = d.querySelector('.cw-progress');
    let a = {
            business: '',
            audience: '',
            competitors: '',
            goal: 'leads',
            budget: String(Math.min(1000, Number(cfg.budget) || 0)),
            ...cfg.answers
        },
        step = 0,
        preview = null,
        busy = false,
        ai = '',
        saved = false,
        attempted = false,
        opener = null,
        scan = null,
        scanStarted = false;
    const qs = [
        ['business', 'What does your business do?',
            'Tell me in your own words. For example: We install and repair residential electrical systems.',
            'Business and services'
        ],
        ['audience', 'Where are your customers?',
            'Tell me who you serve and where. Local, nationwide or online are all fine.',
            'Customers and service area'
        ],
        ['competitors', 'Who are your competitors?',
            'Enter names or website addresses if you know them. It is fine to leave this blank.',
            'Competitors (optional)'
        ],
        ['goal', 'What would you like to accomplish?',
            'Pick the most important goal right now. You can change it later.', 'Your goal'
        ],
        ['budget', 'How much are you comfortable spending on AI each month?',
            'Choose $0 for free local tools only. This is an estimated ContentLode allowance, not a provider billing guarantee.',
            'Monthly AI allowance in USD'
        ]
    ];

    function el(tag, txt, cls) {
        let n = document.createElement(tag);
        if (txt !== undefined) n.textContent = txt;
        if (cls) n.className = cls;
        return n
    }

    function button(txt, fn, primary = false) {
        let n = el('button', txt, primary ? 'cw-primary' : '');
        n.type = 'button';
        n.disabled = busy;
        n.addEventListener('click', fn);
        return n
    }

    function remember() {
        try {
            localStorage.setItem(cfg.seen, '1')
        } catch (e) {}
    }

    function open(e) {
        if (d.open) return;
        opener = e?.currentTarget || document.activeElement;
        remember();
        d.showModal();
        if (!scanStarted && !saved && step === 0) {
            scanStarted = true;
            discover()
        } else render()
    }
    async function discover() {
        body.replaceChildren(el('div', 'GETTING TO KNOW YOUR WEBSITE', 'cw-kicker'), el('h2',
            'Let me take a quick look first.'), el('div',
            'Reading your public WordPress pages and existing settings…', 'cw-bubble'), el('p',
            'Free local check. No AI credits, external calls or changes to your website.'));
        foot.replaceChildren(button('Skip scan', () => {
            scan = null;
            render()
        }));
        let controller = new AbortController(),
            timer = setTimeout(() => controller.abort(), 8000);
        let skip = foot.firstChild;
        try {
            const r = await fetch(cfg.ajax, {
                method: 'POST',
                credentials: 'same-origin',
                body: new URLSearchParams({
                    action: 'clode_wizard',
                    nonce: cfg.nonce,
                    operation: 'scan'
                }),
                signal: controller.signal
            });
            const j = await r.json();
            if (!j.success) throw Error('Scan unavailable');
            if (!d.open || !skip.isConnected) return;
            scan = j.data;
            renderDiscovery()
        } catch (e) {
            if (d.open && skip.isConnected) {
                render();
                msg('Quick scan unavailable. You can continue manually.')
            }
        } finally {
            clearTimeout(timer)
        }
    }

    function renderDiscovery() {
        body.replaceChildren(el('div', 'WEBSITE SNAPSHOT', 'cw-kicker'), el('h2', scan.site ? 'I found ' + scan
            .site + '.' : 'I took a look at your website.'), el('p',
            `${scan.sampled} public pages sampled. Here’s what I found in WordPress. Please confirm anything I suggest.`
            ));
        if (scan.titles.length) {
            const list = el('div', undefined, 'cw-scan-titles');
            scan.titles.forEach(t => list.append(el('span', t)));
            body.append(list)
        }
        for (const [k, label] of [
                ['business', 'Business'],
                ['audience', 'Customers / service area'],
                ['competitors', 'Competitors']
            ]) {
            const v = scan.suggestions[k];
            const n = el('div', undefined, 'cw-task');
            n.append(el('strong', label), el('p', v.value || 'Not enough information yet — I’ll ask you.'));
            if (v.value) n.append(el('small', v.source, 'cw-source'));
            body.append(n)
        }
        body.append(el('p',
            'Existing AI, Google and SEO settings are unchanged. No new competitor research or rendered crawl was run.'
            ));
        foot.replaceChildren(button('Enter everything myself', () => render()), button('Use suggestions & continue',
            () => {
                for (const k of ['business', 'audience', 'competitors'])
                    if (!String(a[k] || '').trim() && scan.suggestions[k].value) a[k] = scan.suggestions[k]
                        .value;
                render()
            }, true))
    }

    function close() {
        if (busy) {
            error.textContent = 'A request is in progress. Please keep this window open.';
            return
        }
        d.close()
    }
    d.querySelector('.cw-close').onclick = close;
    d.addEventListener('cancel', e => {
        if (busy) e.preventDefault()
    });
    d.addEventListener('close', () => {
        if (opener?.focus) opener.focus()
    });
    document.querySelectorAll('[data-clode-wizard]').forEach(x => x.addEventListener('click', open));

    function msg(s) {
        error.textContent = s || ''
    }

    function setBusy(v) {
        busy = v;
        d.querySelectorAll('button, input, textarea, select').forEach(n => n.disabled = v);
        d.setAttribute('aria-busy', String(v))
    }
    async function request(operation, data) {
        setBusy(true);
        msg(operation === 'ai' ? 'Creating your personalized strategy…' : 'Working…');
        try {
            const p = new URLSearchParams({
                action: 'clode_wizard',
                nonce: cfg.nonce,
                operation,
                ...data
            });
            const r = await fetch(cfg.ajax, {
                method: 'POST',
                credentials: 'same-origin',
                body: p
            });
            const j = await r.json();
            if (!j.success) throw Error(j.data?.message || 'Request failed.');
            msg('');
            return j.data
        } catch (e) {
            msg(e.message || 'Request failed. Reload if needed.');
            return null
        } finally {
            setBusy(false)
        }
    }

    function route(t) {
        const u = new URL(cfg.links[t.tab], location.href);
        if (t.bean) u.searchParams.set('bean', t.bean);
        return u.href
    }

    function task(t, link) {
        const n = el('div', undefined, 'cw-task');
        n.append(el('strong', t.title), el('p', t.why));
        if (link) {
            let l = el('a', 'Open this tool', 'cw-action');
            l.href = route(t);
            n.append(l)
        }
        body.append(n)
    }

    function render() {
        body.replaceChildren();
        foot.replaceChildren();
        msg('');
        bar.setAttribute('aria-valuenow', String(Math.min(step, 5)));
        bar.firstElementChild.style.width = (Math.min(step, 5) / 5 * 100) + '%';
        if (saved) {
            body.append(el('div', 'YOUR PLAN IS SAVED', 'cw-kicker'), el('h2', 'You’re ready to grow.'), el('p',
                'Your business profile and estimated spending limits are saved. No pages were published and no automation was enabled.'
                ));
            preview.plan.tasks.forEach(t => task(t, true));
            foot.append(button('Done', close, true), button('Start a new plan', () => {
                saved = false;
                preview = null;
                ai = '';
                attempted = false;
                step = 0;
                render()
            }));
            return
        }
        if (step === 5) {
            const p = preview.plan;
            body.append(el('div', 'YOUR PERSONAL STARTER PLAN', 'cw-kicker'), el('h2', 'Here’s what I recommend.'),
                el('p', 'A practical plan based on your answers, not live competitor research.'));
            const dl = el('dl', undefined, 'cw-answers');
            for (const [k, label] of [
                    ['business', 'Business'],
                    ['audience', 'Customers'],
                    ['competitors', 'Competitors'],
                    ['goal', 'Goal']
                ]) {
                dl.append(el('dt', label), el('dd', k === 'goal' ? cfg.goals[a.goal] : (a[k] || 'Not supplied')))
            }
            body.append(dl);
            p.tasks.forEach(t => task(t, false));
            body.append(el('div',
                `Monthly allowance: $${p.old_monthly.toFixed(2)} → $${p.monthly.toFixed(2)}. Daily allowance: $${p.old_daily.toFixed(2)} → $${p.daily.toFixed(2)}. ${p.seo}.`,
                'cw-summary'), el('p',
                'Saving updates the shared site business profile and existing ContentLode daily/monthly estimated budget controls. Other providers and plugins may incur separate charges. Existing schedules and SEO settings are unchanged. Your business, customer and goal answers will be included in future AI writing requests. Do not enter passwords or private customer data.'
                ));
            if (ai) body.append(el('h3', 'AI strategy suggestions'), el('p', ai, 'cw-ai'));
            else if (p.ready && p.monthly > 0 && !attempted) {
                const l = el('label');
                const c = el('input');
                c.type = 'checkbox';
                l.append(c, document.createTextNode(
                    ' I agree to send my business answers to my configured AI provider for one potentially paid request.'
                    ));
                body.append(l, button('Personalize with AI (optional)', async () => {
                    if (!c.checked) {
                        msg('Confirm the AI request first.');
                        return
                    }
                    attempted = true;
                    const r = await request('ai', {
                        token: preview.token,
                        consent: '1'
                    });
                    if (r) {
                        ai = r.ai;
                        render()
                    } else {
                        const m = error.textContent;
                        render();
                        msg(m)
                    }
                }));
            } else if (!p.ready) body.append(el('p',
                'AI is not configured or is paused. Your free plan is ready without it.'));
            else if (attempted) body.append(el('p',
                'AI personalization has already been attempted for this preview. The free plan is still available.'
                ));
            const l = el('label'),
                c = el('input');
            c.type = 'checkbox';
            l.append(c, document.createTextNode(
                ' I approve saving this business profile and the displayed spending allowances.'));
            body.append(l);
            foot.append(button('Back', () => {
                step = 4;
                render()
            }), button('Save my plan', async () => {
                if (!c.checked) {
                    msg('Approve the profile and budget first.');
                    return
                }
                const r = await request('apply', {
                    token: preview.token,
                    consent: '1'
                });
                if (r) {
                    saved = true;
                    render()
                }
            }, true));
            return
        }
        const [k, q, h, label] = qs[step];
        body.append(el('div', `QUESTION ${step+1} OF 5`, 'cw-kicker'), el('div', q, 'cw-bubble'), el('p', h));
        let input;
        if (k === 'goal') {
            for (const [v, t] of Object.entries(cfg.goals)) {
                let l = el('label', undefined, 'cw-choice'),
                    r = el('input');
                r.type = 'radio';
                r.name = 'cw-goal';
                r.value = v;
                r.checked = a.goal === v;
                r.onchange = () => a.goal = v;
                l.append(r, document.createTextNode(' ' + t));
                body.append(l)
            }
        } else {
            const l = el('label', label);
            l.htmlFor = 'cw-answer';
            input = el(k === 'budget' ? 'input' : 'textarea');
            input.id = 'cw-answer';
            if (k === 'budget') {
                input.type = 'number';
                input.min = '0';
                input.max = '1000';
                input.step = '0.01';
            } else input.maxLength = k === 'business' ? 800 : 500;
            input.value = a[k] ?? '';
            input.oninput = () => a[k] = input.value;
            body.append(l, input);
            if (scan?.suggestions?.[k]?.value) {
                const v = scan.suggestions[k];
                const hint = el('div', undefined, 'cw-scan-hint');
                hint.append(el('small', 'Found in: ' + v.source, 'cw-source'), button('Use website suggestion',
                () => {
                        if (String(a[k] || '').trim() && a[k] !== v.value && !window.confirm(
                                'Replace this answer with the website suggestion?')) return;
                        a[k] = v.value;
                        input.value = v.value
                    }));
                body.append(hint)
            }
            if (k === 'budget') {
                const row = el('div', undefined, 'cw-budget-presets');
                row.setAttribute('role', 'group');
                row.setAttribute('aria-label', 'Quick monthly budget choices');
                const sync = () => row.querySelectorAll('button').forEach(b => b.setAttribute('aria-pressed',
                    String(input.value.trim() !== '' && Number(input.value) === Number(b.dataset.amount))));
                [0, 10, 25, 50].forEach(v => {
                    const b = button('$' + v, () => {
                        a.budget = String(v);
                        input.value = String(v);
                        sync()
                    });
                    b.dataset.amount = String(v);
                    row.append(b)
                });
                input.addEventListener('input', sync);
                body.append(row);
                sync()
            }
        }
        foot.append(button(step ? 'Back' : 'Not now', () => {
            if (step) {
                step--;
                render()
            } else close()
        }), button(step === 4 ? 'Build my free plan' : 'Continue', async () => {
            if (['business', 'audience'].includes(k) && !String(a[k]).trim()) {
                msg('Please enter a short answer.');
                input.focus();
                return
            }
            if (k === 'budget' && (!/^\d{1,4}(\.\d{1,2})?$/.test(String(a.budget)) || Number(a
                    .budget) > 1000)) {
                msg('Enter a budget from $0 to $1,000.');
                return
            }
            if (step < 4) {
                step++;
                render();
                return
            }
            const r = await request('preview', {
                answers: JSON.stringify(a)
            });
            if (r) {
                preview = r;
                step = 5;
                ai = '';
                attempted = false;
                render()
            }
        }, true));
        if (input) input.focus()
    }
    if (cfg.auto) {
        try {
            if (!localStorage.getItem(cfg.seen)) open()
        } catch (e) {
            /* optional auto-open unavailable */ }
    }
})();
