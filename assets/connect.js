(() => {
  'use strict';
  const sessions = new Map();
  const identifier = () => Array.from(crypto.getRandomValues(new Uint8Array(16)), n => n.toString(16).padStart(2, '0')).join('');
  const text = (tag, value, className) => { const el = document.createElement(tag); el.textContent = String(value ?? ''); if (className) el.className = className; return el; };
  const money = cents => new Intl.NumberFormat('de-DE', { style: 'currency', currency: 'EUR' }).format(cents / 100);
  const paymentName = value => ({ invoice: 'Kauf auf Rechnung', prepay: 'Vorkasse', stripe: 'Onlinezahlung mit Stripe' })[value] || value;
  function summaryView(summary, buyer, shipping, merchant = false) {
    const fragment = document.createDocumentFragment();
    const addresses = text('div', '', 'dwo-cc-addresses');
    const address = (label, p) => { const box = document.createElement('div'); box.append(text('h4', label), text('p', [p.company, [p.first_name, p.last_name].filter(Boolean).join(' '), p.street, [p.zip, p.city].filter(Boolean).join(' '), p.email].filter(Boolean).join('\n'), 'dwo-cc-lines')); return box; };
    if(merchant){const provider=document.createElement('div');provider.append(text('h4',summary.merchant.merchant_name),text('p',`${summary.merchant.merchant_address}\n${summary.merchant.merchant_email}`,'dwo-cc-lines'));addresses.append(provider);}
    if (buyer) addresses.append(address('Rechnungsadresse', buyer)); if (shipping) addresses.append(address('Lieferadresse', shipping)); fragment.append(addresses);
    const table = text('table', '', 'dwo-cc-summary-table'); const head = document.createElement('thead'); const title = document.createElement('tr'); title.append(text('th', 'Position'), text('th', 'Betrag')); head.append(title); table.append(head); const body = document.createElement('tbody');
    summary.items.forEach(item => { const row = document.createElement('tr'); const cell = text('td', item.name); cell.append(text('small', `${item.quantity} ${item.unit}`)); row.append(cell, text('td', money(item.gross_cents))); body.append(row); }); table.append(body); fragment.append(table);
    const serviceOnly = summary.delivery === 'service';
    const totals = text('dl', '', 'dwo-cc-totals');
    [['Zwischensumme netto', summary.subtotal_net_cents], ['Versand brutto', summary.shipping_net_cents + summary.shipping_tax_cents], ['Enthaltene Umsatzsteuer', summary.tax_cents], ['Gesamtbetrag', summary.gross_cents]].forEach(([label, amount], i) => { if (serviceOnly && i === 1) return; const row = text('div', '', i === 3 ? 'dwo-cc-total' : ''); row.append(text('dt', label), text('dd', money(amount))); totals.append(row); }); fragment.append(totals);
    if (summary.small_business) fragment.append(text('p', 'Kein Umsatzsteuerausweis gemäß § 19 UStG.', 'dwo-cc-meta'));
    const handling = serviceOnly ? 'Die Abwicklung Ihrer Dienstleistung wird mit Ihnen abgestimmt.'
      : `Lieferart: ${summary.delivery === 'pickup' ? 'Abholung' : 'Versand innerhalb Deutschlands'}`;
    fragment.append(text('p', `${handling}\nZahlungsart: ${paymentName(summary.payment)}`, 'dwo-cc-lines'));
    const titles = { payment_info: 'Zahlungsinformationen', delivery: 'Versand & Lieferung', terms: 'Geschäftsbedingungen', withdrawal: 'Widerrufsinformation', withdrawal_form: 'Widerrufsformular' };
    Object.entries(titles).forEach(([key, title]) => { if (!summary.merchant[key] || (serviceOnly && key === 'delivery')) return; const details = document.createElement('details'); details.append(text('summary', title), text('p', summary.merchant[key], 'dwo-cc-lines')); fragment.append(details); });
    return fragment;
  }
  function endpoint(base, suffix) {
    const url = new URL(base, location.href);
    const route = url.searchParams.get('rest_route');
    if (route !== null) {
      url.searchParams.set('rest_route', route.replace(/\/$/, '') + '/' + suffix);
    } else {
      url.pathname = url.pathname.replace(/\/$/, '') + '/' + suffix;
    }
    return url;
  }
  function start(root) {
    const api = root.dataset.api; const feedback = root.querySelector('.dwo-cc-feedback');
    if (!feedback) return;
    const message = (value, error = false) => { feedback.textContent = value; feedback.classList.toggle('is-error', error); feedback.classList.add('is-visible'); };
    // Public routes use a secure guest cookie plus per-session CSRF. A guest WP nonce
    // must not be sent with an administrator's WP login cookies.
    if (!sessions.has(api)) sessions.set(api, fetch(endpoint(api, 'session'), { credentials: 'same-origin', cache: 'no-store', headers: { Accept: 'application/json' } }).then(async response => { const json = await response.json(); if (!response.ok || !json.ok) throw new Error(json.message || 'Die Sitzung konnte nicht gestartet werden.'); return json; }));
    const session = sessions.get(api);
    async function call(action, payload) {
      const s = await session;
      const response = await fetch(endpoint(api, 'action/' + action), { method: 'POST', credentials: 'same-origin', cache: 'no-store', headers: { 'Content-Type': 'application/json', Accept: 'application/json', 'X-DWOCCRM-CSRF': s.csrf }, body: JSON.stringify(payload) });
      let result; try { result = await response.json(); } catch (_) { throw new Error('Die Übertragung wurde noch nicht bestätigt. Bitte den Vorgang nicht mehrfach absenden.'); }
      if (!response.ok || !result.ok) { const e = new Error(result.message || 'Der Vorgang konnte nicht bestätigt werden.'); e.reason = result.code; throw e; } return result;
    }
    async function busy(button, work) { if (button.disabled) return; const old = button.textContent; button.disabled = true; button.setAttribute('aria-busy', 'true'); button.textContent = 'Wird verarbeitet …'; try { await work(); } catch (error) { message(error.message, true); } finally { button.disabled = false; button.removeAttribute('aria-busy'); button.textContent = old; } }
    const shopUrl = new URL(root.dataset.return, location.href);
    function page(step, operation) {
      const url = new URL(shopUrl);
      if (step === 'receipt') url.searchParams.set('cc_order', operation);
      else if (step !== 'shop') url.searchParams.set('cc_step', step);
      return url;
    }
    function receiptPage(receipt) {
      location.replace(page('receipt', receipt.operation_id));
    }

    const cartNode = root.querySelector('[data-cart]');
    if (cartNode) {
      root.querySelectorAll('[data-product-details]').forEach(link => {
        const dialog = document.getElementById(link.dataset.productDetails);
        if (typeof dialog?.showModal !== 'function') return;
        link.setAttribute('aria-haspopup', 'dialog');
        dialog.addEventListener('close', () => link.focus({ preventScroll: true }));
        link.addEventListener('click', event => {
          if (event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
          event.preventDefault();
          dialog.showModal();
        });
      });
      const checkoutStart = root.querySelector('[data-checkout-start]');
      function drawCart(cart) {
        cartNode.replaceChildren();
        checkoutStart.hidden = !cart.length;
        if (!cart.length) {
          cartNode.append(text('p', 'Ihr Warenkorb ist noch leer.', 'dwo-cc-meta'));
          return;
        }
        const list = text('ul', '', 'dwo-cc-cart-list');
        let total = 0;
        let priced = true;
        cart.forEach(item => {
          const row = document.createElement('li');
          row.append(text('strong', item.name));
          const label = text('label', `Menge (${item.unit || 'Stück'})`);
          const qty = document.createElement('input');
          Object.assign(qty, { type: 'number', min: '0.01', max: '1000', step: '0.01', value: item.quantity });
          qty.setAttribute('aria-label', `Menge für ${item.name}`);
          label.append(qty);
          if (Number.isInteger(item.unit_gross_cents)) {
            const amount = Math.round(item.unit_gross_cents * Number(item.quantity));
            total += amount;
            row.append(text('span', money(amount)));
          } else priced = false;

          const actions = text('div', '', 'dwo-cc-cart-actions');
          const update = text('button', 'Aktualisieren', 'dwo-cc-secondary');
          update.type = 'button';
          update.addEventListener('click', () => busy(update, async () => {
            if (!qty.reportValidity()) return;
            const result = await call('cart', { mode: 'update', id: item.id, quantity: qty.value });
            drawCart(result.cart);
            message('Warenkorb aktualisiert.');
          }));
          const remove = text('button', 'Entfernen', 'dwo-cc-secondary');
          remove.type = 'button';
          remove.addEventListener('click', () => busy(remove, async () => {
            const result = await call('cart', { mode: 'remove', id: item.id });
            drawCart(result.cart);
            message('Artikel entfernt.');
          }));
          actions.append(update, remove);
          row.append(label, actions);
          list.append(row);
        });
        cartNode.append(list);
        if (priced) cartNode.append(text('p', `Warenwert: ${money(total)}`, 'dwo-cc-total'));
        cartNode.append(text('p', 'Zuzüglich gegebenenfalls Versand. Den verbindlichen Gesamtpreis prüfen Sie in der Bestellübersicht.', 'dwo-cc-meta'));
      }
      checkoutStart.addEventListener('click', () => location.assign(page('details')));
      root.querySelectorAll('[data-add]').forEach(button => button.addEventListener('click', () => busy(button, async () => {
        const quantity = button.closest('.dwo-cc-add').querySelector('input');
        if (!quantity.reportValidity()) return;
        const result = await call('cart', { mode: 'add', id: button.dataset.add, quantity: quantity.value });
        drawCart(result.cart);
        message('Der Artikel ist im Warenkorb.');
      })));
      session.then(s => drawCart(s.cart)).catch(error => {
        cartNode.replaceChildren(text('p', 'Der Warenkorb konnte nicht geladen werden.'));
        message(error.message, true);
      });
      return;
    }

    const fields = (data, prefix) => {
      const result = {};
      for (const [key, value] of data.entries()) {
        if (key.startsWith(prefix + '[') && key.endsWith(']')) result[key.slice(prefix.length + 1, -1)] = value;
      }
      return result;
    };

    const details = root.querySelector('[data-checkout-details]');
    if (details) {
      const toggle = details.querySelector('[data-shipping-toggle]');
      const shipping = details.querySelector('[data-shipping]');
      const syncShipping = () => {
        toggle.disabled = details.elements.delivery.value !== 'shipping';
        toggle.closest('label').hidden = toggle.disabled;
        shipping.hidden = shipping.disabled = toggle.disabled || !toggle.checked;
      };
      toggle.addEventListener('change', syncShipping);
      details.elements.delivery.addEventListener('change', syncShipping);
      const button = details.querySelector('button[type="submit"]');
      details.addEventListener('submit', event => {
        event.preventDefault();
        busy(button, async () => {
          const data = new FormData(details);
          const result = await call('checkout', {
            mode: 'prepare',
            buyer: fields(data, 'buyer'),
            shipping_address: data.has('different_shipping') ? fields(data, 'shipping_address') : null,
            delivery: data.get('delivery'),
            payment: data.get('payment')
          });
          if (result.receipt) receiptPage(result.receipt);
          else location.assign(page('review'));
        });
      });
      session.then(async s => {
        const result = await call('checkout', { mode: 'read' });
        if (result.receipt) return receiptPage(result.receipt);
        if (!s.cart.length) { root.querySelector('[data-checkout-empty]').hidden = false; return; }
        const section = details.querySelector('[data-delivery-section]');
        const serviceMode = details.elements.delivery.querySelector('option[value="service"]');
        const serviceOnly = Boolean(serviceMode) && s.cart.every(line => line.requires_delivery === false);
        if (serviceMode) {
          for (const option of details.elements.delivery.options) {
            option.disabled = option.hidden = serviceOnly ? option.value !== 'service' : option.value === 'service';
          }
          details.elements.delivery.value = serviceOnly ? 'service' : [...details.elements.delivery.options].find(option => !option.disabled)?.value ?? '';
          section.hidden = serviceOnly;
          section.parentElement.classList.toggle('dwo-cc-service-only', serviceOnly);
          if (serviceOnly) root.querySelector('h2').textContent = 'Kontaktdaten und Zahlung';
        }
        const draft = result.checkout;
        if (draft) {
          for (const [prefix, address] of [['buyer', draft.buyer], ['shipping_address', draft.shipping_address]]) {
            Object.entries(address || {}).forEach(([name, value]) => {
              const field = details.elements.namedItem(`${prefix}[${name}]`);
              if (field) field.value = value;
            });
          }
          for (const name of ['delivery', 'payment']) {
            const select = details.elements[name];
            if (Array.from(select.options).some(option => !option.disabled && option.value === draft[name])) select.value = draft[name];
          }
          toggle.checked = Boolean(draft.shipping_address);
        }
        syncShipping();
        details.hidden = false;
      }).catch(error => message(error.message, true));
      return;
    }

    const loading = root.querySelector('[data-stage-loading]');
    const review = root.querySelector('[data-review-panel]');
    if (review) {
      const form = review.querySelector('form');
      const button = form.querySelector('button[type="submit"]');
      const recovery = root.querySelector('[data-review-recovery]');
      let draft;
      function needsReview(messageText) {
        review.hidden = true;
        recovery.hidden = false;
        message(messageText, true);
      }
      call('checkout', { mode: 'read' }).then(result => {
        if (result.receipt) return receiptPage(result.receipt);
        draft = result.checkout;
        if (!draft?.summary) return needsReview('Bitte prüfen Sie zuerst Ihre Kontaktdaten und den aktuellen Gesamtpreis.');
        review.querySelector('[data-summary]').replaceChildren(summaryView(draft.summary, draft.buyer, draft.shipping_address, true));
        const privacy = form.querySelector('[data-checkout-privacy]');
        if (privacy.dataset.privacyUrl) {
          const link = text('a', 'Datenschutzhinweise');
          link.href = privacy.dataset.privacyUrl;
          link.target = '_blank';
          link.rel = 'noopener';
          privacy.append(link);
        } else if (draft.summary.merchant.privacy) {
          const disclosure = document.createElement('details');
          disclosure.append(text('summary', 'Datenschutzhinweise'), text('p', draft.summary.merchant.privacy, 'dwo-cc-lines'));
          privacy.append(disclosure);
        } else return needsReview('Die Datenschutzhinweise fehlen. Bitte kontaktieren Sie den Anbieter.');
        review.hidden = false;
        button.disabled = false;
      }).catch(error => needsReview(error.message)).finally(() => { loading.hidden = true; });
      form.addEventListener('submit', event => {
        event.preventDefault();
        if (!draft?.summary) return;
        busy(button, async () => {
          const data = new FormData(form);
          try {
            const { receipt } = await call('checkout', {
              mode: 'confirm', checkout_id: draft.id, website_check: data.get('website_check') || '',
              accepted_terms: data.has('accepted_terms'), privacy_acknowledged: data.has('privacy_acknowledged')
            });
            if (receipt.status === 'needs_confirmation') needsReview(receipt.message);
            else receiptPage(receipt);
          } catch (error) {
            if (error.reason === 'price_confirmation') needsReview(error.message);
            else throw error;
          }
        });
      });
      return;
    }

    const receiptPanel = root.querySelector('[data-receipt]');
    if (receiptPanel) {
      const operation = new URL(location.href).searchParams.get('cc_order');
      const pending = ['pending', 'sending', 'retry'];
      let timer;
      function shopLink() {
        const link = text('a', 'Weiter einkaufen');
        link.href = shopUrl;
        return link;
      }
      function printButton() {
        const print = text('button', 'Drucken / als PDF speichern', 'dwo-cc-secondary');
        print.type = 'button';
        print.addEventListener('click', () => {
          const disclosures = Array.from(receiptPanel.querySelectorAll('details:not([open])'));
          disclosures.forEach(item => { item.open = true; });
          document.body.classList.add('dwo-cc-printing');
          try { window.print(); } finally {
            document.body.classList.remove('dwo-cc-printing');
            disclosures.forEach(item => { item.open = false; });
          }
        });
        return print;
      }
      function renderOrder(order) {
        const rejected = order.status === 'rejected';
        receiptPanel.replaceChildren(text('h2', rejected ? 'Ihre Bestellung wurde abgelehnt' : 'Vielen Dank für Ihre Bestellung!'));
        if (!rejected) receiptPanel.append(text('p', `Ihnen wird eine Bestelleingangsbestätigung an ${order.buyer.email} zugesendet.`));
        receiptPanel.append(text('p', `Bestellnummer: ${order.reference}`), text('p', order.payment.message));
        if (order.created_at) {
          const date = new Intl.DateTimeFormat('de-DE', { dateStyle: 'medium', timeStyle: 'short', timeZone: 'Europe/Berlin' });
          receiptPanel.append(text('p', date.format(new Date(order.created_at * 1000)), 'dwo-cc-meta'));
        }
        receiptPanel.append(summaryView(order.summary, order.buyer, order.shipping_address, true));
        const actions = text('div', '', 'dwo-cc-receipt-actions');
        if (order.summary.payment === 'stripe' && order.status !== 'rejected') {
          if (!['paid', 'processing', 'review'].includes(order.payment.status)) {
            const pay = text('button', 'Onlinezahlung öffnen');
            pay.type = 'button';
            pay.addEventListener('click', () => busy(pay, async () => {
              const result = await call('payment', { operation_id: operation, return_url: shopUrl.href });
              if (!result.payment.checkout_url) return loadReceipt();
              const target = new URL(result.payment.checkout_url);
              if (target.origin !== 'https://checkout.stripe.com' || target.username || target.password) {
                throw new Error('Die Zahlungsadresse konnte nicht bestätigt werden.');
              }
              location.assign(target.href);
            }));
            actions.append(pay);
          }
          actions.append(refreshButton('Zahlungsstatus prüfen'));
        }
        actions.append(printButton(), shopLink());
        receiptPanel.append(actions);
      }
      function refreshButton(label = 'Status aktualisieren') {
        const button = text('button', label, 'dwo-cc-secondary');
        button.type = 'button';
        button.addEventListener('click', () => busy(button, () => loadReceipt()));
        return button;
      }
      async function loadReceipt(attempt = 0) {
        clearTimeout(timer);
        const { receipt } = await call('checkout_status', { operation_id: operation });
        loading.hidden = true;
        receiptPanel.hidden = false;
        if (receipt.status === 'processed') {
          try {
            const { order } = await call('order_status', { operation_id: operation });
            renderOrder(order);
          } catch (_) {
            receiptPanel.replaceChildren(text('h2', 'Vielen Dank für Ihre Bestellung!'),
              text('p', `Bestellnummer: ${receipt.reference}`),
              text('p', 'Die vollständigen Bestelldaten konnten momentan nicht geladen werden.'),
              refreshButton());
          }
        } else {
          receiptPanel.replaceChildren(text('h2', pending.includes(receipt.status) ? 'Bestellung wird übertragen' : 'Bestellung prüfen'),
            text('p', receipt.message), text('p', `Vorgang: ${operation.slice(0, 12)}`));
          if (receipt.status === 'needs_confirmation') {
            const link = text('a', 'Zur Bestellübersicht');
            link.href = page('details');
            receiptPanel.append(link);
          } else receiptPanel.append(refreshButton());
          if (pending.includes(receipt.status) && attempt < 12) {
            timer = setTimeout(() => loadReceipt(attempt + 1).catch(error => message(error.message, true)), 5000);
          }
        }
      }
      session.then(s => {
        if (!operation || !s.operations.includes(operation)) throw new Error('Diese Bestellung ist in Ihrer aktuellen Sitzung nicht verfügbar.');
        return loadReceipt();
      }).catch(error => {
        message(error.message, true);
        root.querySelector('[data-receipt-return]').hidden = false;
      }).finally(() => { loading.hidden = true; });
      return;
    }

    const form = root.querySelector('form[data-kind]');
    if (!form) return;
    const kind = form.dataset.kind;
    const quoteOptions = Array.from(form.querySelectorAll('[name="items"]'));
    quoteOptions.forEach(option => {
      const row = option.closest('.dwo-cc-quote-item');
      const amount = row.querySelector('.dwo-cc-quote-amount');
      const quantity = amount.querySelector('input');
      const sync = () => {
        amount.hidden = !option.checked;
        quantity.disabled = !option.checked;
        quantity.required = option.checked;
      };
      option.addEventListener('change', sync);
      sync();
    });
    const operation = identifier();
    function showReceipt(receipt) {
      const label = receipt.reference || receipt.operation_id.slice(0, 12);
      message((receipt.status === 'processed' && root.dataset.success ? root.dataset.success : receipt.message) + ` Vorgang: ${label}`,
        ['failed', 'needs_confirmation'].includes(receipt.status));
    }
    function poll(attempt = 0) {
      if (attempt >= 12) return;
      setTimeout(async () => {
        try {
          const { receipt } = await call('status', { operation_id: operation });
          showReceipt(receipt);
          if (['pending', 'retry', 'sending'].includes(receipt.status)) poll(attempt + 1);
        } catch (_) { /* Polling never resubmits. */ }
      }, Math.min(30000, 3000 + attempt * 2000));
    }
    const submit = form.querySelector('button[type="submit"]');
    form.addEventListener('submit', event => {
      event.preventDefault();
      if (kind === 'quote_request' && !quoteOptions.some(option => option.checked)) {
        message('Bitte wählen Sie mindestens ein Produkt oder eine Leistung aus.', true);
        quoteOptions[0]?.focus();
        return;
      }
      busy(submit, async () => {
        const data = new FormData(form);
        const payload = { kind, operation_id: operation, website_check: data.get('website_check') || '',
          privacy_acknowledged: data.has('privacy_acknowledged'), person: fields(data, 'person'),
          message: data.get('message') || '', subject: data.get('subject') || '' };
        if (kind !== 'contact') {
          payload.items = Array.from(form.querySelectorAll('[name="items"]:checked'), input => ({
            id: input.value,
            quantity: input.closest('.dwo-cc-quote-item').querySelector('input[type="number"]').value
          }));
        }
        const { receipt } = await call('submit', payload);
        showReceipt(receipt);
        form.querySelectorAll('input,textarea,select').forEach(element => { element.disabled = true; });
        submit.hidden = true;
        if (['pending', 'retry', 'sending'].includes(receipt.status)) poll();
      });
    });
  }
  document.querySelectorAll('[data-dwo-connect]').forEach(start);
})();
