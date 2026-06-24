/**
 * wizard.js - logica wizard-ului in Vanilla JS.
 * Construieste obiectul de configurare (referinta centrala) pas cu pas
 * si il trimite la /api/config/save si /api/publish.
 */
(function () {
    'use strict';

    const TOTAL_STEPS = 5;
    let currentStep = 1;

    // Starea wizard-ului = forma config JSON din CONTEXT.md
    const state = {
        template: null,          // slug template
        branding: {},            // business_name, description, logo_url
        fields: {},              // campuri specifice template-ului
        modules: [],             // slug-uri module selectate
        modulesConfig: {},       // setari per modul (ex: program booking)
    };

    // Zilele saptamanii pentru configurarea programului (booking).
    const WEEKDAYS = [
        { key: 'mon', label: 'Luni' },
        { key: 'tue', label: 'Marti' },
        { key: 'wed', label: 'Miercuri' },
        { key: 'thu', label: 'Joi' },
        { key: 'fri', label: 'Vineri' },
        { key: 'sat', label: 'Sambata' },
        { key: 'sun', label: 'Duminica' },
    ];

    // Program implicit: Luni-Vineri 09-17, weekend inchis.
    function defaultSchedule() {
        const s = {};
        WEEKDAYS.forEach(d => {
            const open = d.key !== 'sat' && d.key !== 'sun';
            s[d.key] = { open: open, start: '09:00', end: '17:00' };
        });
        return s;
    }

    let templates = [];          // incarcate din /api/templates

    // Nume prietenoase pentru module (pentru tag-urile de la alegerea temei).
    const MODULE_NAMES = {
        booking: 'Programari',
        ecommerce: 'Magazin online',
    };

    // --- Utilitare DOM ---
    const $ = (sel, ctx = document) => ctx.querySelector(sel);
    const $$ = (sel, ctx = document) => Array.from(ctx.querySelectorAll(sel));

    const stepsIndicator = $('#stepsIndicator');
    const btnPrev = $('#btnPrev');
    const btnNext = $('#btnNext');
    const btnPublish = $('#btnPublish');

    async function api(path, options) {
        const res = await fetch(path, options);
        const data = await res.json().catch(() => ({}));
        if (!res.ok) {
            const msg = data.error || ('Eroare HTTP ' + res.status);
            const details = data.details ? '\n- ' + data.details.join('\n- ') : '';
            throw new Error(msg + details);
        }
        return data;
    }

    // --- Navigare pasi ---
    function showStep(n) {
        currentStep = n;
        $$('.step').forEach(s => {
            s.hidden = Number(s.dataset.step) !== n;
        });
        $$('#stepsIndicator li').forEach(li => {
            const step = Number(li.dataset.step);
            li.classList.toggle('active', step === n);
            li.classList.toggle('done', step < n);
        });
        btnPrev.hidden = n === 1;
        btnNext.hidden = n === TOTAL_STEPS;
        btnPublish.hidden = n !== TOTAL_STEPS;

        if (n === 3) renderDynamicFields();
        if (n === 4) renderModuleList();
        if (n === 5) { updateStep5Labels(); renderModuleConfig(); }
    }

    // Validarea pasului curent inainte de a avansa.
    function validateStep(n) {
        if (n === 1) {
            if (!state.template) { alert('Alege un template pentru a continua.'); return false; }
        }
        if (n === 2) {
            const input = $('input[name="business_name"]');
            if (!input.value.trim()) {
                input.classList.add('invalid');
                input.focus();
                return false;
            }
            input.classList.remove('invalid');
            state.branding.business_name = input.value.trim();
            state.branding.description = $('input[name="description"]').value.trim();
            state.branding.logo_url = $('input[name="logo_url"]').value.trim();
        }
        if (n === 3) {
            let valid = true;
            $$('#dynamicFields [data-key]').forEach(el => {
                if (el.required && !el.value.trim()) { el.classList.add('invalid'); valid = false; }
                else el.classList.remove('invalid');
            });
            if (!valid) { alert('Completeaza campurile obligatorii (*).'); return false; }
            collectDynamicFields();
        }
        if (n === 4) {
            state.modules = $$('#moduleList input[type="checkbox"]:checked').map(c => c.value);
        }
        return true;
    }

    btnNext.addEventListener('click', () => {
        if (validateStep(currentStep) && currentStep < TOTAL_STEPS) {
            showStep(currentStep + 1);
        }
    });
    btnPrev.addEventListener('click', () => {
        if (currentStep === 3) collectDynamicFields();   // pastreaza campurile (inclusiv grupuri)
        if (currentStep === 5) collectModulesConfig();    // pastreaza setarile modulelor
        if (currentStep > 1) showStep(currentStep - 1);
    });

    // Reconstruieste state.fields din DOM (curata sloturile de grup sterse).
    function collectDynamicFields() {
        const fresh = {};
        $$('#dynamicFields [data-key]').forEach(el => {
            const v = el.value.trim();
            if (v !== '') fresh[el.dataset.key] = v;
        });
        state.fields = fresh;
    }

    // --- Pas 1: template-uri ---
    async function loadTemplates() {
        const grid = $('#templateGrid');
        try {
            templates = await api('/api/templates');
        } catch (e) {
            grid.innerHTML = '<p class="loading">Nu s-au putut incarca template-urile: ' + e.message + '</p>';
            return;
        }
        grid.innerHTML = '';
        templates.forEach(t => {
            const card = document.createElement('div');
            card.className = 'template-card';
            card.dataset.slug = t.slug;

            const tags = (t.modules && t.modules.length)
                ? t.modules.map(m => '<span class="tag">' + (MODULE_NAMES[m] || m) + '</span>').join('')
                : '<span class="tag tag--muted">fara module suplimentare</span>';

            card.innerHTML =
                '<img class="preview" src="' + (t.preview_image_url || '') + '" alt="' + t.name + '" ' +
                    'onerror="this.classList.add(\'preview--broken\');this.removeAttribute(\'src\')" />' +
                '<h3>' + t.name + '</h3>' +
                '<div class="tags">' + tags + '</div>' +
                '<a href="' + (t.demo_url || '#') + '" target="_blank" rel="noopener">Vezi demo live &rarr;</a>';
            card.addEventListener('click', (ev) => {
                if (ev.target.tagName === 'A') return; // lasa link-ul demo
                state.template = t.slug;
                $$('.template-card').forEach(c => c.classList.remove('selected'));
                card.classList.add('selected');
            });
            grid.appendChild(card);
        });
    }

    // --- Pas 3: campuri dinamice per template ---
    function renderDynamicFields() {
        const container = $('#dynamicFields');
        const tpl = templates.find(t => t.slug === state.template);
        const fields = (tpl && tpl.fields) || [];

        container.innerHTML = '';
        if (!fields.length) {
            container.innerHTML = '<p class="hint">Acest template nu are campuri suplimentare.</p>';
            return;
        }

        fields.forEach(f => {
            if (f.type === 'group') {
                container.appendChild(renderGroup(f));
                return;
            }

            const label = document.createElement('label');
            const reqMark = f.required ? ' <span class="req">*</span>' : '';
            label.innerHTML = f.label + reqMark;

            let el;
            if (f.type === 'textarea') {
                el = document.createElement('textarea');
            } else {
                el = document.createElement('input');
                el.type = f.type || 'text';
            }
            el.dataset.key = f.key;
            el.required = !!f.required;
            if (f.placeholder) el.placeholder = f.placeholder;
            // Pastreaza valoarea introdusa anterior sau default-ul.
            el.value = state.fields[f.key] !== undefined
                ? state.fields[f.key]
                : (f.default || '');

            label.appendChild(el);
            container.appendChild(label);
        });
    }

    // Grup repetabil (ex: servicii, statistici). Genereaza chei plate
    // {prefix}{i}_{subkey} (1-indexat), renumerotate la add/remove.
    function renderGroup(f) {
        const wrap = document.createElement('div');
        wrap.className = 'field-group';
        wrap.dataset.group = f.prefix;
        wrap.dataset.subkeys = f.item_fields.map(s => s.key).join(',');
        wrap.innerHTML = '<h4>' + f.label + '</h4>';

        const itemsBox = document.createElement('div');
        itemsBox.className = 'group-items';
        wrap.appendChild(itemsBox);

        // Cate elemente are deja (din state.fields, dupa prima sub-cheie).
        const firstSub = f.item_fields[0].key;
        let count = 0;
        for (let i = 1; i <= f.max; i++) {
            if (state.fields[f.prefix + i + '_' + firstSub] !== undefined && state.fields[f.prefix + i + '_' + firstSub] !== '') count = i;
        }

        const addBtn = document.createElement('button');
        addBtn.type = 'button';
        addBtn.className = 'btn btn--ghost';
        addBtn.textContent = '+ ' + (f.add_label || 'Adauga');

        function renumber() {
            // Renumeroteaza data-key-urile secvential dupa ordinea din DOM.
            Array.from(itemsBox.children).forEach((row, idx) => {
                const n = idx + 1;
                row.querySelectorAll('[data-sub]').forEach(inp => {
                    inp.dataset.key = f.prefix + n + '_' + inp.dataset.sub;
                });
                const t = row.querySelector('.group-item__title');
                if (t) t.textContent = f.label + ' ' + n;
            });
            addBtn.style.display = itemsBox.children.length >= f.max ? 'none' : '';
        }

        function addItem(values) {
            if (itemsBox.children.length >= f.max) return;
            const row = document.createElement('div');
            row.className = 'group-item';
            const head = document.createElement('div');
            head.className = 'group-item__head';
            head.innerHTML = '<span class="group-item__title"></span><a href="#" class="group-item__del" title="Sterge">×</a>';
            row.appendChild(head);

            f.item_fields.forEach(sub => {
                const lbl = document.createElement('label');
                lbl.textContent = sub.label;
                let el = sub.type === 'textarea' ? document.createElement('textarea') : document.createElement('input');
                if (sub.type !== 'textarea') el.type = sub.type || 'text';
                el.dataset.sub = sub.key;
                if (sub.placeholder) el.placeholder = sub.placeholder;
                el.value = (values && values[sub.key]) || '';
                lbl.appendChild(el);
                row.appendChild(lbl);
            });

            head.querySelector('.group-item__del').addEventListener('click', e => {
                e.preventDefault();
                row.remove();
                renumber();
            });

            itemsBox.appendChild(row);
            renumber();
        }

        // Populeaza cu elementele existente.
        for (let i = 1; i <= count; i++) {
            const vals = {};
            f.item_fields.forEach(sub => { vals[sub.key] = state.fields[f.prefix + i + '_' + sub.key] || ''; });
            addItem(vals);
        }

        addBtn.addEventListener('click', () => addItem(null));
        wrap.appendChild(addBtn);
        return wrap;
    }

    // --- Pas 4: module ---
    let allModules = [];     // catalogul complet, incarcat o data

    async function loadModules() {
        try {
            allModules = await api('/api/modules');
        } catch (e) {
            allModules = [];
        }
    }

    // Modulele suportate de template-ul ales (din fields.json).
    function supportedModules() {
        const tpl = templates.find(t => t.slug === state.template);
        return (tpl && tpl.modules) || [];
    }

    // Randeaza lista de module filtrata dupa template-ul ales.
    function renderModuleList() {
        const list = $('#moduleList');
        const supported = supportedModules();

        // Pastreaza in selectie doar modulele suportate de tema curenta.
        state.modules = state.modules.filter(slug => supported.indexOf(slug) !== -1);

        const usable = allModules.filter(m => supported.indexOf(m.slug) !== -1);
        if (!usable.length) {
            list.innerHTML = '<p class="hint">Aceasta tema nu are module suplimentare disponibile. ' +
                'Poti trece direct la publicare.</p>';
            return;
        }

        list.innerHTML = '';
        usable.forEach(m => {
            const active = Number(m.is_active) === 1;
            const checked = state.modules.indexOf(m.slug) !== -1;
            const card = document.createElement('div');
            card.className = 'module-card' + (active ? '' : ' disabled');
            const badge = active ? '' : '<span class="badge">in curand</span>';
            card.innerHTML =
                '<input type="checkbox" value="' + m.slug + '"' +
                    (active ? '' : ' disabled') + (checked ? ' checked' : '') + ' />' +
                '<div class="meta"><strong>' + m.name + badge + '</strong>' +
                '<div class="hint" style="margin:0">' + (m.description || '') + '</div></div>' +
                '<div class="price">' + Number(m.price).toFixed(0) + ' RON/luna</div>';
            list.appendChild(card);
        });
    }

    // Nume scurt si prietenos pentru un modul (pentru etichete).
    function moduleLabel(slug) {
        const m = allModules.find(x => x.slug === slug);
        if (!m) return slug;
        return m.name.replace(/\s*\(.*\)\s*/, '').trim(); // "Programari (booking)" -> "Programari"
    }

    // Actualizeaza titlul pasului 5 si eticheta din indicator in functie de module.
    function updateStep5Labels() {
        const li = $('#stepsIndicator li[data-step="5"]');
        const h2 = $('.step[data-step="5"] h2');
        const mods = state.modules.slice();

        let title, chip;
        if (!mods.length) {
            title = 'Publicare';
            chip = 'Publicare';
        } else if (mods.length === 1) {
            title = 'Configurare ' + moduleLabel(mods[0]);
            chip = moduleLabel(mods[0]);
        } else {
            title = 'Configurare module';
            chip = 'Module';
        }
        if (h2) h2.textContent = title;
        if (li) li.innerHTML = '<span>5</span> ' + chip;
    }

    // --- Pas 5: configurare module ---
    function buildConfig() {
        collectModulesConfig();
        return {
            template: state.template,
            branding: state.branding,
            fields: state.fields,
            modules: state.modules,
            modules_config: state.modulesConfig,
        };
    }

    // Randeaza UI-ul de configurare pentru fiecare modul activ.
    function renderModuleConfig() {
        const container = $('#moduleConfig');
        container.innerHTML = '';

        if (!state.modules.length) {
            container.innerHTML = '<p class="hint">Nu ai activat module suplimentare. ' +
                'Site-ul tau e gata de publicare — apasa <strong>Publica site-ul</strong>.</p>';
            return;
        }

        if (state.modules.indexOf('booking') !== -1) {
            container.appendChild(renderBookingConfig());
        }
        if (state.modules.indexOf('ecommerce') !== -1) {
            container.appendChild(renderEcommerceConfig());
        }
    }

    // Etichete pentru pragul de discount, in functie de filosofie.
    const DISCOUNT_TYPES = {
        order_value: { label: 'Valoric, pe comanda', threshold: 'Suma minima comanda (RON)' },
        product_qty: { label: 'Cantitativ, pe produs', threshold: 'Cantitate minima per produs' },
        loyalty:     { label: 'Fidelizare, pe cumparator', threshold: 'Nr. minim comenzi anterioare' },
    };

    // Configurator e-commerce: produse + reguli de discount.
    function renderEcommerceConfig() {
        const cfg = state.modulesConfig.ecommerce || {};
        const products = cfg.products && cfg.products.length ? cfg.products : [{ name: '', price: '', description: '', image: '' }];
        const discount = cfg.discount || { type: 'order_value', tiers: [{ threshold: '', percent: '' }] };

        const wrap = document.createElement('div');
        wrap.className = 'module-config';
        wrap.innerHTML =
            '<h3>Magazin online — produse si discounturi</h3>' +
            '<label>Moneda<input type="text" id="shopCurrency" value="' + (cfg.currency || 'RON') + '" style="max-width:120px" /></label>' +
            '<h4 style="margin-top:1rem">Produse</h4>' +
            '<div id="shopProducts"></div>' +
            '<button type="button" class="btn btn--ghost" id="addProduct">+ Adauga produs</button>' +
            '<h4 style="margin-top:1.5rem">Regula de discount <span class="hint" style="font-weight:400">(optional)</span></h4>' +
            '<label>Filosofie discount' +
                '<select id="discountType">' +
                    '<option value="none"' + (!discount.type || discount.type === 'none' ? ' selected' : '') + '>Fara discount</option>' +
                    Object.keys(DISCOUNT_TYPES).map(function (k) {
                        return '<option value="' + k + '"' + (discount.type === k ? ' selected' : '') + '>' + DISCOUNT_TYPES[k].label + '</option>';
                    }).join('') +
                '</select>' +
            '</label>' +
            '<p class="hint" id="discountHint"></p>' +
            '<div id="discountTiers"></div>' +
            '<button type="button" class="btn btn--ghost" id="addTier">+ Adauga prag</button>';

        const prodBox = wrap.querySelector('#shopProducts');
        products.forEach(function (p) { prodBox.appendChild(productRow(p)); });
        wrap.querySelector('#addProduct').addEventListener('click', function () {
            prodBox.appendChild(productRow({ name: '', price: '', description: '', image: '' }));
        });
        prodBox.addEventListener('click', function (e) {
            if (e.target.dataset.remove !== undefined) e.target.closest('.prod-row').remove();
        });

        const tierBox = wrap.querySelector('#discountTiers');
        const typeSel = wrap.querySelector('#discountType');
        const hint = wrap.querySelector('#discountHint');

        const addTierBtn = wrap.querySelector('#addTier');

        function renderTiers(type, tiers) {
            tierBox.innerHTML = '';
            // "Fara discount" -> ascunde editorul de praguri.
            if (type === 'none' || !DISCOUNT_TYPES[type]) {
                hint.textContent = 'Nu se acorda niciun discount automat.';
                addTierBtn.style.display = 'none';
                return;
            }
            addTierBtn.style.display = '';
            (tiers && tiers.length ? tiers : [{ threshold: '', percent: '' }]).forEach(function (t) {
                tierBox.appendChild(tierRow(type, t));
            });
            hint.textContent = 'Prag = ' + DISCOUNT_TYPES[type].threshold + '. Se aplica pragul cel mai mare atins.';
        }
        renderTiers(discount.type || 'none', discount.tiers);

        typeSel.addEventListener('change', function () { renderTiers(typeSel.value, []); });
        wrap.querySelector('#addTier').addEventListener('click', function () {
            tierBox.appendChild(tierRow(typeSel.value, { threshold: '', percent: '' }));
        });
        tierBox.addEventListener('click', function (e) {
            if (e.target.dataset.remove !== undefined) e.target.closest('.tier-row').remove();
        });

        return wrap;
    }

    function productRow(p) {
        const row = document.createElement('div');
        row.className = 'prod-row';
        row.innerHTML =
            '<input type="text" class="prod-name" placeholder="Nume produs" value="' + (p.name || '') + '" />' +
            '<input type="number" class="prod-price" placeholder="Pret" step="0.01" value="' + (p.price !== '' && p.price != null ? p.price : '') + '" />' +
            '<input type="text" class="prod-desc" placeholder="Descriere scurta" value="' + (p.description || '') + '" />' +
            '<input type="url" class="prod-image" placeholder="URL imagine (optional)" value="' + (p.image || '') + '" />' +
            '<a href="#" data-remove class="prod-del" title="Sterge">×</a>';
        return row;
    }

    function tierRow(type, t) {
        const row = document.createElement('div');
        row.className = 'tier-row';
        row.innerHTML =
            '<input type="number" class="tier-threshold" step="0.01" placeholder="' + DISCOUNT_TYPES[type].threshold + '" value="' + (t.threshold !== '' && t.threshold != null ? t.threshold : '') + '" />' +
            '<input type="number" class="tier-percent" step="0.1" placeholder="% discount" value="' + (t.percent !== '' && t.percent != null ? t.percent : '') + '" />' +
            '<a href="#" data-remove class="tier-del" title="Sterge">×</a>';
        return row;
    }

    // Editor de program saptamanal pentru modulul booking.
    function renderBookingConfig() {
        const schedule = (state.modulesConfig.booking && state.modulesConfig.booking.schedule) || defaultSchedule();

        const duration = (state.modulesConfig.booking && state.modulesConfig.booking.duration) || 60;

        const wrap = document.createElement('div');
        wrap.className = 'module-config';
        wrap.innerHTML = '<h3>Programari — orar de functionare</h3>' +
            '<p class="hint">Bifeaza zilele in care se pot face programari si alege intervalul orar. ' +
            'Sloturile se genereaza automat in functie de durata aleasa.</p>' +
            '<label>Durata unei programari' +
                '<select id="bookingDuration">' +
                    [30, 45, 60, 90, 120].map(function (m) {
                        return '<option value="' + m + '"' + (m === duration ? ' selected' : '') + '>' + m + ' minute</option>';
                    }).join('') +
                '</select>' +
            '</label>';

        const table = document.createElement('div');
        table.className = 'schedule';
        table.id = 'bookingSchedule';

        WEEKDAYS.forEach(d => {
            const cfg = schedule[d.key] || { open: false, start: '09:00', end: '17:00' };
            const row = document.createElement('div');
            row.className = 'schedule__row';
            row.dataset.day = d.key;
            row.innerHTML =
                '<label class="schedule__day">' +
                    '<input type="checkbox" class="sch-open"' + (cfg.open ? ' checked' : '') + ' /> ' +
                    d.label +
                '</label>' +
                '<input type="time" class="sch-start" value="' + (cfg.start || '09:00') + '"' + (cfg.open ? '' : ' disabled') + ' />' +
                '<span class="schedule__sep">–</span>' +
                '<input type="time" class="sch-end" value="' + (cfg.end || '17:00') + '"' + (cfg.open ? '' : ' disabled') + ' />';

            // Activeaza/dezactiveaza orele dupa starea checkbox-ului.
            const chk = row.querySelector('.sch-open');
            const start = row.querySelector('.sch-start');
            const end = row.querySelector('.sch-end');
            chk.addEventListener('change', () => {
                start.disabled = end.disabled = !chk.checked;
            });

            table.appendChild(row);
        });

        wrap.appendChild(table);
        return wrap;
    }

    // Citeste setarile modulelor din DOM in state.
    function collectModulesConfig() {
        state.modulesConfig = {};

        const sched = $('#bookingSchedule');
        if (state.modules.indexOf('booking') !== -1 && sched) {
            const schedule = {};
            $$('.schedule__row', sched).forEach(row => {
                const open = row.querySelector('.sch-open').checked;
                schedule[row.dataset.day] = {
                    open: open,
                    start: row.querySelector('.sch-start').value || '09:00',
                    end: row.querySelector('.sch-end').value || '17:00',
                };
            });
            const durEl = $('#bookingDuration');
            state.modulesConfig.booking = {
                schedule: schedule,
                duration: durEl ? parseInt(durEl.value, 10) : 60,
            };
        }

        if (state.modules.indexOf('ecommerce') !== -1 && $('#shopProducts')) {
            const products = $$('#shopProducts .prod-row').map(row => ({
                name: row.querySelector('.prod-name').value.trim(),
                price: parseFloat(row.querySelector('.prod-price').value) || 0,
                description: row.querySelector('.prod-desc').value.trim(),
                image: row.querySelector('.prod-image').value.trim(),
            })).filter(p => p.name !== '');

            const tiers = $$('#discountTiers .tier-row').map(row => ({
                threshold: parseFloat(row.querySelector('.tier-threshold').value) || 0,
                percent: parseFloat(row.querySelector('.tier-percent').value) || 0,
            })).filter(t => t.percent > 0);

            state.modulesConfig.ecommerce = {
                currency: ($('#shopCurrency') && $('#shopCurrency').value.trim()) || 'RON',
                products: products,
                discount: { type: $('#discountType') ? $('#discountType').value : 'order_value', tiers: tiers },
            };
        }
    }

    // --- Publicare ---
    btnPublish.addEventListener('click', async () => {
        const result = $('#publishResult');
        btnPublish.disabled = true;
        btnPublish.textContent = 'Se publica...';
        try {
            const data = await api('/api/publish', {
                method: 'POST',
                headers: { 'Content-Type': 'application/json' },
                body: JSON.stringify(buildConfig()),
            });
            result.hidden = false;
            result.classList.remove('error');
            result.innerHTML = 'Site publicat cu succes! ' +
                '<a href="' + data.url + '" target="_blank" rel="noopener">Vezi site-ul (' + data.slug + ') &rarr;</a>';
        } catch (e) {
            result.hidden = false;
            result.classList.add('error');
            result.textContent = 'Publicare esuata: ' + e.message;
        } finally {
            btnPublish.disabled = false;
            btnPublish.textContent = 'Publica site-ul';
        }
    });

    // --- Init ---
    loadTemplates();
    loadModules();
    showStep(1);
})();
