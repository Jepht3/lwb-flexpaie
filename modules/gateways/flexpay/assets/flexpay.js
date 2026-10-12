/* FlexPay for WHMCS — payment widget */
(function () {
  'use strict';

  var POLL_INTERVAL = 5000;
  var POLL_TIMEOUT = 10 * 60 * 1000;

  function post(endpoint, data) {
    var body = new FormData();
    Object.keys(data).forEach(function (k) { body.append(k, data[k]); });
    return fetch(endpoint, { method: 'POST', body: body, credentials: 'same-origin' })
      .then(function (r) { return r.json(); });
  }

  function Widget(root) {
    this.root = root;
    this.endpoint = root.dataset.endpoint;
    this.cardMode = root.dataset.cardMode || 'iframe';
    this.status = root.querySelector('.fpw-status');
    this.statusText = root.querySelector('.fpw-status-text');
    this.retry = root.querySelector('.fpw-retry');
    this.modal = root.querySelector('.fpw-modal');
    this.frame = root.querySelector('.fpw-frame');
    this.popupLink = root.querySelector('.fpw-popup-link');
    this.tx = null;
    this.timer = null;
    this.bind();
  }

  Widget.prototype.bind = function () {
    var self = this;
    var root = this.root;

    root.querySelectorAll('.fpw-tab').forEach(function (tab) {
      tab.addEventListener('click', function () {
        if (self.busy) return;
        root.querySelectorAll('.fpw-tab').forEach(function (t) {
          var on = t === tab;
          t.classList.toggle('is-active', on);
          t.setAttribute('aria-selected', on ? 'true' : 'false');
        });
        root.querySelectorAll('.fpw-panel').forEach(function (p) {
          p.hidden = p.dataset.panel !== tab.dataset.tab;
        });
      });
    });

    root.querySelectorAll('[data-pay]').forEach(function (btn) {
      btn.addEventListener('click', function () { self.pay(btn.dataset.pay, btn); });
    });

    var phone = root.querySelector('input[name="phone"]');
    if (phone) {
      phone.addEventListener('keydown', function (e) {
        if (e.key === 'Enter') { e.preventDefault(); self.pay('mobile', root.querySelector('[data-pay="mobile"]')); }
      });
    }

    var copy = root.querySelector('[data-copy]');
    if (copy) {
      copy.addEventListener('click', function () {
        var input = copy.parentNode.querySelector('input');
        input.select();
        var done = function () { copy.textContent = 'Copié ✓'; setTimeout(function () { copy.textContent = 'Copier'; }, 2000); };
        if (navigator.clipboard) navigator.clipboard.writeText(input.value).then(done, function () { document.execCommand('copy'); done(); });
        else { document.execCommand('copy'); done(); }
      });
    }

    this.retry.addEventListener('click', function () { self.reset(); });
    root.querySelector('.fpw-close').addEventListener('click', function () { self.closeModal(true); });

    window.addEventListener('message', function (e) {
      if (e.origin !== window.location.origin || !e.data || e.data.flexpay !== 'return') return;
      if (!self.tx || e.data.reference !== self.tx.reference) return;
      self.closeModal(false);
      if (e.data.result === 'approve') {
        self.show('Vérification du paiement…');
        self.check();
      } else {
        self.fail(e.data.result === 'decline' ? 'Paiement refusé par la banque.' : 'Paiement annulé.');
      }
    });
  };

  Widget.prototype.pay = function (method, btn) {
    if (this.busy) return;
    var self = this;
    var data = {
      action: 'initiate',
      method: method,
      invoice: this.root.dataset.invoice,
      expires: this.root.dataset.expires,
      signature: this.root.dataset.signature,
      source: this.root.dataset.source
    };

    if (method === 'mobile') {
      var phone = this.root.querySelector('input[name="phone"]').value.replace(/\D+/g, '');
      if (phone.length < 9) {
        this.fail('Saisissez un numéro Mobile Money valide (ex. 812345678).', true);
        return;
      }
      data.phone = phone;
    }

    // Popups must be opened synchronously on click to avoid blockers.
    var popup = null;
    if (method === 'card' && this.cardMode === 'popup') {
      popup = window.open('', 'flexpay_card', 'width=520,height=720');
    }

    this.busy = true;
    btn.disabled = true;
    this.show(method === 'mobile' ? 'Envoi de la demande de paiement…' : 'Préparation du paiement sécurisé…');

    post(this.endpoint, data).then(function (res) {
      btn.disabled = false;
      if (!res.ok) {
        if (popup) popup.close();
        self.fail(res.message || 'Paiement impossible.');
        return;
      }
      self.tx = { reference: res.reference, access: res.access, returnUrl: res.return_url };

      if (method === 'mobile') {
        self.show(res.message);
      } else if (self.cardMode === 'redirect') {
        window.location.href = res.url;
        return;
      } else if (popup) {
        popup.location.href = res.url;
        self.show('Finalisez le paiement dans la fenêtre sécurisée…');
      } else {
        self.openModal(res.url);
        self.show('Finalisez le paiement dans le formulaire sécurisé…');
      }
      self.startPolling();
    }).catch(function () {
      btn.disabled = false;
      if (popup) popup.close();
      self.fail('Erreur réseau. Vérifiez votre connexion et réessayez.');
    });
  };

  Widget.prototype.openModal = function (url) {
    this.frame.src = url;
    this.popupLink.href = url;
    this.modal.hidden = false;
    document.body.style.overflow = 'hidden';
  };

  Widget.prototype.closeModal = function (byUser) {
    if (this.modal.hidden) return;
    this.modal.hidden = true;
    this.frame.src = 'about:blank';
    document.body.style.overflow = '';
    if (byUser) {
      this.show('Vérification du paiement…');
      this.retry.hidden = false;
      this.check();
    }
  };

  Widget.prototype.startPolling = function () {
    var self = this;
    this.started = Date.now();
    clearInterval(this.timer);
    this.timer = setInterval(function () {
      if (Date.now() - self.started > POLL_TIMEOUT) {
        clearInterval(self.timer);
        self.fail('Délai dépassé. Si vous avez payé, la facture sera mise à jour automatiquement dans quelques minutes.');
        return;
      }
      self.check();
    }, POLL_INTERVAL);
  };

  Widget.prototype.check = function () {
    if (!this.tx || this.checking) return;
    var self = this;
    this.checking = true;
    post(this.endpoint, { action: 'status', reference: this.tx.reference, access: this.tx.access })
      .then(function (res) {
        self.checking = false;
        if (!res.ok) return;
        if (res.status === 'success') {
          clearInterval(self.timer);
          self.closeModal(false);
          self.success(res.message);
        } else if (res.status === 'failed' || res.status === 'expired') {
          clearInterval(self.timer);
          self.closeModal(false);
          self.fail(res.message);
        } else if (res.status === 'review') {
          clearInterval(self.timer);
          self.show(res.message);
          self.status.classList.add('is-ok');
        }
      })
      .catch(function () { self.checking = false; });
  };

  Widget.prototype.show = function (text) {
    this.status.hidden = false;
    this.status.classList.remove('is-ok', 'is-err');
    this.statusText.textContent = text;
    this.retry.hidden = true;
  };

  Widget.prototype.success = function (text) {
    var self = this;
    this.show(text + ' Mise à jour de la facture…');
    this.status.classList.add('is-ok');
    this.root.querySelectorAll('.fpw-panel, .fpw-tabs').forEach(function (el) { el.hidden = true; });
    setTimeout(function () {
      if (self.tx && self.tx.returnUrl) window.location.href = self.tx.returnUrl;
      else window.location.reload();
    }, 2500);
  };

  Widget.prototype.fail = function (text, keepIdle) {
    this.busy = false;
    this.show(text);
    this.status.classList.add('is-err');
    this.retry.hidden = !!keepIdle;
    if (!keepIdle) this.tx = null;
  };

  Widget.prototype.reset = function () {
    clearInterval(this.timer);
    this.tx = null;
    this.busy = false;
    this.status.hidden = true;
  };

  function init() {
    document.querySelectorAll('.fpw').forEach(function (el) {
      if (!el.fpw) el.fpw = new Widget(el);
    });
  }

  if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', init);
  else init();
})();
