(() => {
    'use strict';
    const cfg = window.clodeConcierge,
        d = document.getElementById('cc-dialog'),
        launch = document.getElementById('cc-launch');
    if (!cfg || !d || !launch) return;
    const form = d.querySelector('form'),
        q = d.querySelector('textarea'),
        thread = d.querySelector('.cc-thread'),
        error = d.querySelector('.cc-error'),
        body = d.querySelector('.cc-body');
    let busy = false,
        lastQuote = null;
    const el = (tag, text, cls) => {
        const n = document.createElement(tag);
        if (text !== undefined) n.textContent = text;
        if (cls) n.className = cls;
        return n;
    };
    const scroll = () => {
        body.scrollTop = body.scrollHeight;
    };

    function status(b) {
        busy = b;
        form.querySelector('button').disabled = b;
        d.querySelectorAll('.cc-chips button,.cc-ai').forEach(n => n.disabled = b || n.dataset.used === '1');
        form.setAttribute('aria-busy', String(b));
    }
    async function request(op, fields) {
        const p = new URLSearchParams({
            action: 'clode_concierge',
            nonce: cfg.nonce,
            operation: op,
            ...fields
        });
        const res = await fetch(cfg.ajax, {
            method: 'POST',
            credentials: 'same-origin',
            body: p
        });
        const r = await res.json();
        if (!res.ok || !r.success) throw Error(r.data?.message || 'Could not complete this request.');
        return r.data;
    }

    function invalidate() {
        if (lastQuote) {
            lastQuote.disabled = true;
            lastQuote.dataset.used = '1';
            lastQuote.textContent = 'Estimate replaced';
            lastQuote = null;
        }
    }

    function bubble(title, text, cls = '') {
        const b = el('div', undefined, 'cc-bubble ' + cls);
        b.append(el('strong', title), el('p', text));
        thread.append(b);
        scroll();
        return b;
    }
    async function ask(text) {
        if (busy || !text.trim()) return;
        invalidate();
        error.textContent = '';
        bubble('You', text, 'cc-user');
        q.value = '';
        status(true);
        try {
            const r = await request('ask', {
                question: text
            });
            const a = r.advice,
                b = bubble(a.title, a.answer);
            for (const note of a.notes) b.append(el('p', note, 'cc-note'));
            const url = cfg.links[a.intent];
            if (url) {
                const link = el('a', 'Open recommended tool →', 'cc-link');
                link.href = url;
                b.append(link);
            }
            if (r.quote) {
                const quote = r.quote,
                    box = el('div', undefined, 'cc-quote');
                box.append(el('strong', 'Want a personalized AI answer?'), el('p',
                    `${quote.provider} · estimated allowance $${Number(quote.allowance).toFixed(4)}. Sends your question, sampled public page titles and approved business profile to the configured provider. Actual charges may differ.`
                    ));
                const btn = el('button', 'Request AI advice', 'cc-ai');
                btn.type = 'button';
                lastQuote = btn;
                btn.addEventListener('click', async () => {
                    if (busy || btn.dataset.used === '1') return;
                    btn.dataset.used = '1';
                    btn.textContent = 'AI request attempted';
                    lastQuote = null;
                    status(true);
                    error.textContent = '';
                    try {
                        const out = await request('ai', {
                            token: quote.token,
                            consent: '1'
                        });
                        bubble('AI advice — review before acting', out.answer);
                    } catch (e) {
                        error.textContent = e.message + ' No automatic retry.';
                    } finally {
                        status(false);
                        scroll();
                    }
                });
                box.append(btn);
                b.append(box);
            } else b.append(el('p',
                'Optional AI advice is unavailable or outside the configured allowance. Free guidance remains available.',
                'cc-note'));
            scroll();
        } catch (e) {
            error.textContent = e.message;
        } finally {
            status(false);
        }
    }
    launch.addEventListener('click', () => {
        if (!d.open) {
            d.showModal();
            q.focus();
        }
    });
    d.querySelector('.cc-close').addEventListener('click', () => d.close());
    d.addEventListener('close', () => launch.focus());
    form.addEventListener('submit', e => {
        e.preventDefault();
        ask(q.value);
    });
    d.querySelectorAll('.cc-chips button').forEach(b => b.addEventListener('click', () => ask(b.textContent)));
})();
