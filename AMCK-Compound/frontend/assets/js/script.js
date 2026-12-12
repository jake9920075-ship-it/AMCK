(function () {
  const page = document.body.dataset.page;
  const NAV_ITEMS = [
    ['index.html', 'Dashboard', 'dashboard'],
    ['units.html', 'Units', 'units'],
    ['tenants.html', 'Tenants', 'tenants'],
    ['payments.html', 'Rent & Payments', 'payments'],
    ['payment-history.html', 'Payment History', 'history']
  ];

  const STATUS_CLASSES = {
    Paid: 'badge-paid',
    Overdue: 'badge-overdue',
    Pending: 'badge-pending',
    Vacant: 'badge-vacant',
    Occupied: 'badge-occupied',
    Active: 'badge-paid',
    'Moved Out': 'badge-vacant'
  };

  function esc(value) {
    return String(value === null || value === undefined ? '' : value).replace(/[&<>"']/g, function (c) {
      return {
        '&': '&amp;',
        '<': '&lt;',
        '>': '&gt;',
        '"': '&quot;',
        "'": '&#39;'
      }[c];
    });
  }

  function money(amount) {
    return 'P' + Number(amount || 0).toLocaleString('en-PH', {
      minimumFractionDigits: 0,
      maximumFractionDigits: 2
    });
  }

  function fmtDate(iso) {
    if (!iso || !/^\d{4}-\d{2}-\d{2}/.test(iso)) return '-';
    return Api.parseISO(iso).toLocaleDateString('en-US', {
      year: 'numeric',
      month: 'long',
      day: 'numeric'
    });
  }

  function ordinal(n) {
    const suffixes = ['th', 'st', 'nd', 'rd'];
    const v = Number(n) % 100;
    return n + (suffixes[(v - 20) % 10] || suffixes[v] || suffixes[0]);
  }

  function value(v) {
    return v === null || v === undefined || v === '' ? '-' : esc(v);
  }

  function unitLabel(unit) {
    return 'Unit ' + unit.number;
  }

  function badge(status) {
    if (!status) return '<span class="muted">-</span>';
    return '<span class="badge ' + (STATUS_CLASSES[status] || '') + '">' + esc(status) + '</span>';
  }

  function tenantNames(unit) {
    return unit.tenants && unit.tenants.length
      ? unit.tenants.map(function (t) { return esc(t.name); }).join(', ')
      : '<span class="muted">No tenant</span>';
  }

  function emptyState(title, text) {
    return '<div class="empty-state"><h2>' + esc(title) + '</h2><p>' + esc(text) + '</p></div>';
  }

  function toast(message, type) {
    let host = document.getElementById('toast-host');
    if (!host) {
      host = document.createElement('div');
      host.id = 'toast-host';
      host.setAttribute('role', 'status');
      document.body.appendChild(host);
    }
    const el = document.createElement('div');
    el.className = 'toast' + (type === 'error' ? ' toast-error' : '');
    el.textContent = message;
    host.appendChild(el);
    setTimeout(function () {
      el.classList.add('toast-out');
      setTimeout(function () { el.remove(); }, 300);
    }, 2800);
  }

  let activeModal = null;

  function closeModal() {
    if (!activeModal) return;
    const modal = activeModal;
    activeModal = null;
    modal.overlay.remove();
    document.body.classList.remove('modal-open');
    if (modal.returnFocus && modal.returnFocus.focus) modal.returnFocus.focus();
    if (modal.onClose) modal.onClose();
  }

  function openModal(options) {
    closeModal();
    const overlay = document.createElement('div');
    overlay.className = 'modal-overlay';
    overlay.innerHTML =
      '<div class="modal' + (options.wide ? ' modal-wide' : '') + '" role="dialog" aria-modal="true" aria-labelledby="modal-title">' +
      '<div class="modal-head"><h2 id="modal-title">' + esc(options.title) + '</h2>' +
      '<button type="button" class="icon-btn" data-close-modal aria-label="Close">&times;</button></div>' +
      '<div class="modal-body">' + options.body + '</div></div>';
    overlay.addEventListener('mousedown', function (e) {
      if (e.target === overlay) closeModal();
    });
    activeModal = {
      overlay: overlay,
      returnFocus: document.activeElement,
      onClose: options.onClose
    };
    document.body.appendChild(overlay);
    document.body.classList.add('modal-open');
    const first = overlay.querySelector('.modal-body input:not([readonly]), .modal-body select, .modal-body textarea, .modal-body .btn');
    if (first) first.focus();
    return overlay.querySelector('.modal-body');
  }

  function confirmDialog(options) {
    let confirmed = false;
    const body = openModal({
      title: options.title,
      body:
        '<p class="modal-text">' + options.message + '</p>' +
        '<div class="modal-actions">' +
        '<button type="button" class="btn btn-ghost" data-close-modal>Cancel</button>' +
        '<button type="button" class="btn ' + (options.danger ? 'btn-danger' : 'btn-primary') + '" data-confirm>' +
        esc(options.confirmText || 'Confirm') + '</button>' +
        '</div>',
      onClose: function () {
        if (!confirmed && options.onCancel) options.onCancel();
      }
    });
    body.querySelector('[data-confirm]').addEventListener('click', function () {
      confirmed = true;
      closeModal();
      if (options.onConfirm) options.onConfirm();
    });
  }

  function showFormError(form, message) {
    const box = form.querySelector('.form-error');
    if (!box) return;
    box.textContent = message;
    box.hidden = false;
  }

  function bindForm(form, handler) {
    let busy = false;
    form.addEventListener('submit', async function (e) {
      e.preventDefault();
      if (busy) return;
      busy = true;
      try {
        await handler();
      } finally {
        busy = false;
      }
    });
  }

  document.addEventListener('click', function (e) {
    if (e.target.closest('[data-close-modal]')) closeModal();
  });

  document.addEventListener('keydown', function (e) {
    if (e.key === 'Escape') closeModal();
  });

  function renderNav() {
    const host = document.getElementById('navbar');
    if (!host) return;
    host.innerHTML =
      '<div class="nav-inner">' +
      '<a class="brand" href="index.html"><span class="brand-icon"></span><span><strong>AMCK Compound</strong><small>Apartment Management System</small></span></a>' +
      '<button type="button" class="nav-toggle" aria-label="Toggle menu" aria-expanded="false">&#9776;</button>' +
      '<nav class="nav-links" id="nav-links" aria-label="Main">' +
      NAV_ITEMS.map(function (item) {
        return '<a href="' + item[0] + '"' + (item[2] === page ? ' class="active" aria-current="page"' : '') + '>' + esc(item[1]) + '</a>';
      }).join('') +
      '<button type="button" class="btn btn-light btn-sm" id="logout-btn">Log out</button>' +
      '</nav></div>';

    const toggle = host.querySelector('.nav-toggle');
    const links = host.querySelector('#nav-links');
    toggle.addEventListener('click', function () {
      const open = links.classList.toggle('open');
      toggle.setAttribute('aria-expanded', String(open));
    });

    host.querySelector('#logout-btn').addEventListener('click', async function () {
      await Api.logout();
      window.location.reload();
    });
  }

 
function renderGate() {
  document.body.classList.add('locked');

  const gate = document.createElement('div');
  gate.className = 'gate';

  gate.innerHTML =
    '<form class="gate-card" id="gate-form">' +
      '<div class="gate-icon"></div>' +
      '<h1>AMCK Compound</h1>' +
      '<p class="muted">Apartment Management System</p>' +

      '<div id="email-step">' +
        '<label for="gate-email">Enter your Email account</label>' +
        '<input id="gate-email" type="email" autocomplete="email" placeholder="Enter your Gmail address" required>' +
        '<button class="btn btn-primary btn-block" id="send-pin" type="button">Send PIN</button>' +
      '</div>' +

      '<div id="pin-step" hidden>' +
        '<p class="muted">Enter the six-digit PIN sent to your Gmail.</p>' +
        '<label for="gate-pin">Verification PIN</label>' +
        '<input id="gate-pin" type="text" inputmode="numeric" maxlength="6" pattern="[0-9]{6}" autocomplete="one-time-code" placeholder="Enter 6-digit PIN" required>' +
        '<button class="btn btn-primary btn-block" type="submit">Verify & Login</button>' +
        '<button class="btn btn-block" id="resend-pin" type="button">Resend PIN</button>' +
        '<button class="btn btn-block" id="change-email" type="button">Change Gmail</button>' +
      '</div>' +

      '<p class="gate-error" id="gate-error" role="alert" hidden></p>' +
      '<p class="muted" id="gate-message" role="status"></p>' +
    '</form>';

  document.body.appendChild(gate);

  const form = gate.querySelector('#gate-form');
  const emailInput = gate.querySelector('#gate-email');
  const pinInput = gate.querySelector('#gate-pin');
  const emailStep = gate.querySelector('#email-step');
  const pinStep = gate.querySelector('#pin-step');
  const sendButton = gate.querySelector('#send-pin');
  const resendButton = gate.querySelector('#resend-pin');
  const changeButton = gate.querySelector('#change-email');
  const errorBox = gate.querySelector('#gate-error');
  const messageBox = gate.querySelector('#gate-message');

  let currentEmail = '';
  let resendTimer = null;

  function showError(message) {
    errorBox.textContent = message;
    errorBox.hidden = false;
    messageBox.textContent = '';
  }

  function showMessage(message) {
    messageBox.textContent = message;
    errorBox.hidden = true;
  }

  function startCooldown(seconds) {
    let remaining = seconds;

    resendButton.disabled = true;
    resendButton.textContent = 'Resend PIN (' + remaining + 's)';

    clearInterval(resendTimer);

    resendTimer = setInterval(function () {
      remaining--;

      if (remaining <= 0) {
        clearInterval(resendTimer);
        resendButton.disabled = false;
        resendButton.textContent = 'Resend PIN';
      } else {
        resendButton.textContent = 'Resend PIN (' + remaining + 's)';
      }
    }, 1000);
  }

  async function sendPin() {
    const email = emailInput.value.trim().toLowerCase();

    if (!email) {
      showError('Please enter your Gmail address.');
      emailInput.focus();
      return;
    }

    if (!/^[^\s@]+@(gmail\.com|googlemail\.com)$/i.test(email)) {
      showError('Please enter a valid Gmail address.');
      emailInput.focus();
      return;
    }

    sendButton.disabled = true;
    resendButton.disabled = true;
    showMessage('Sending PIN...');

    try {
      const result = await Api.requestOtp(email);

      currentEmail = email;
      emailStep.hidden = true;
      pinStep.hidden = false;

      showMessage(result.message || 'Check your Gmail for the PIN.');
      startCooldown(60);
      pinInput.focus();

    } catch (error) {
      showError(error.message || 'Unable to send PIN.');
      sendButton.disabled = false;
    }
  }

  sendButton.addEventListener('click', sendPin);

  resendButton.addEventListener('click', async function () {
    resendButton.disabled = true;
    showMessage('Requesting another PIN...');

    try {
      const result = await Api.requestOtp(currentEmail);
      showMessage(result.message || 'A new PIN has been sent.');
      startCooldown(60);
      pinInput.value = '';
      pinInput.focus();
    } catch (error) {
      showError(error.message || 'Unable to resend PIN.');
      if (error.status === 429) {
        startCooldown(60);
      } else {
        resendButton.disabled = false;
      }
    }
  });

  changeButton.addEventListener('click', function () {
    clearInterval(resendTimer);
    pinStep.hidden = true;
    emailStep.hidden = false;
    pinInput.value = '';
    sendButton.disabled = false;
    resendButton.disabled = false;
    showMessage('');
    errorBox.hidden = true;
    emailInput.focus();
  });

  form.addEventListener('submit', async function (event) {
    event.preventDefault();

    const pin = pinInput.value.trim();

    if (!/^\d{6}$/.test(pin)) {
      showError('Enter the six-digit PIN.');
      pinInput.focus();
      return;
    }

    const verifyButton = form.querySelector('button[type="submit"]');
    verifyButton.disabled = true;
    showMessage('Verifying PIN...');

    try {
      await Api.verifyOtp(currentEmail, pin);
      window.location.href = 'index.html';
    } catch (error) {
      showError(error.message || 'Invalid or expired PIN.');
      pinInput.select();
    } finally {
      verifyButton.disabled = false;
    }
  });

  emailInput.focus();
}

  function paymentsTable(payments) {
    return (
      '<div class="table-wrap"><table><thead><tr><th>Date Paid</th><th>Covered Due Date</th><th class="num">Amount</th></tr></thead><tbody>' +
      payments.map(function (p) {
        return '<tr><td>' + fmtDate(p.paidOn) + '</td><td>' + fmtDate(p.dueDate) + '</td><td class="num">' + money(p.amount) + '</td></tr>';
      }).join('') +
      '</tbody></table></div>'
    );
  }

  async function markPaidFlow(unitId, done) {
    const unit = await Api.getUnit(unitId);
    if (!unit) return;
    confirmDialog({
      title: 'Mark as Paid',
      message:
        'Mark <strong>' + esc(unitLabel(unit)) + '</strong> as paid for <strong>' +
        fmtDate(unit.dueDate) + '</strong> (' + money(unit.rent) + ')?' +
        '<br>The next due date will be <strong>' + fmtDate(Api.nextDueAfter(unit)) + '</strong>.',
      confirmText: 'Mark as Paid',
      onConfirm: async function () {
        try {
          await Api.markPaid(unitId);
          toast(unitLabel(unit) + ' marked as paid.');
          if (done) await done();
        } catch (error) {
          toast(error.message, 'error');
        }
      }
    });
  }

  function openLightbox(urls, start) {
    let index = start || 0;
    let scale = 1;

    const el = document.createElement('div');
    el.className = 'lightbox';
    el.innerHTML =
      '<div class="lightbox-bar">' +
      '<button type="button" class="btn btn-light btn-sm" data-lb="out" aria-label="Zoom out">&minus;</button>' +
      '<button type="button" class="btn btn-light btn-sm" data-lb="reset">Reset</button>' +
      '<button type="button" class="btn btn-light btn-sm" data-lb="in" aria-label="Zoom in">+</button>' +
      '<button type="button" class="btn btn-light btn-sm" data-lb="close" aria-label="Close">&times;</button></div>' +
      (urls.length > 1
        ? '<button type="button" class="lightbox-nav lightbox-prev" data-lb="prev" aria-label="Previous photo">&lsaquo;</button>' +
          '<button type="button" class="lightbox-nav lightbox-next" data-lb="next" aria-label="Next photo">&rsaquo;</button>'
        : '') +
      '<div class="lightbox-stage"><img alt="Unit photo"></div>';

    const stage = el.querySelector('.lightbox-stage');
    const img = el.querySelector('img');

    function apply() {
      img.src = urls[index];
      img.style.width = scale === 1 ? 'auto' : (scale * 100) + '%';
      img.style.maxWidth = scale === 1 ? '100%' : 'none';
      img.style.maxHeight = scale === 1 ? 'calc(100vh - 72px)' : 'none';
      img.style.cursor = scale === 1 ? 'zoom-in' : 'grab';
      if (scale === 1) {
        stage.scrollLeft = 0;
        stage.scrollTop = 0;
      }
    }

    function setScale(next) {
      scale = Math.max(1, Math.min(5, next));
      apply();
    }

    function go(step) {
      index = (index + step + urls.length) % urls.length;
      scale = 1;
      apply();
    }

    function close() {
      document.removeEventListener('keydown', onKey, true);
      el.remove();
    }

    function onKey(e) {
      if (e.key === 'Escape') { e.stopPropagation(); close(); }
      else if (e.key === 'ArrowLeft' && urls.length > 1) go(-1);
      else if (e.key === 'ArrowRight' && urls.length > 1) go(1);
      else if (e.key === '+' || e.key === '=') setScale(scale + 0.5);
      else if (e.key === '-') setScale(scale - 0.5);
    }

    el.addEventListener('click', function (e) {
      const btn = e.target.closest('[data-lb]');
      if (btn) {
        const a = btn.dataset.lb;
        if (a === 'close') close();
        else if (a === 'in') setScale(scale + 0.5);
        else if (a === 'out') setScale(scale - 0.5);
        else if (a === 'reset') setScale(1);
        else if (a === 'prev') go(-1);
        else if (a === 'next') go(1);
        return;
      }
      if (e.target === stage) close();
    });

    img.addEventListener('dblclick', function () {
      setScale(scale === 1 ? 2.5 : 1);
    });

    el.addEventListener('wheel', function (e) {
      e.preventDefault();
      setScale(scale + (e.deltaY < 0 ? 0.25 : -0.25));
    }, { passive: false });

    // Drag to pan when zoomed in.
    let drag = null;
    stage.addEventListener('mousedown', function (e) {
      if (scale === 1) return;
      drag = { x: e.clientX, y: e.clientY, left: stage.scrollLeft, top: stage.scrollTop };
      e.preventDefault();
    });
    window.addEventListener('mousemove', function (e) {
      if (!drag || !el.isConnected) return;
      stage.scrollLeft = drag.left - (e.clientX - drag.x);
      stage.scrollTop = drag.top - (e.clientY - drag.y);
    });
    window.addEventListener('mouseup', function () { drag = null; });

    document.addEventListener('keydown', onKey, true);
    document.body.appendChild(el);
    apply();
  }

  function tenantHistoryTable(rows) {
    return (
      '<div class="table-wrap"><table><thead><tr><th>Tenant</th><th>Contact</th><th>Move-in</th><th>Move-out</th><th>Status</th></tr></thead><tbody>' +
      rows.map(function (t) {
        return '<tr><td>' + esc(t.name) + '</td><td>' + esc(t.mobile || '-') + '</td><td>' +
          fmtDate(t.moveInDate) + '</td><td>' +
          (t.moveOutDate ? fmtDate(t.moveOutDate) : '<span class="muted">Current</span>') +
          '</td><td>' + badge(t.status) + '</td></tr>';
      }).join('') +
      '</tbody></table></div>'
    );
  }

  async function openShareModal(unitId) {
    const unit = await Api.getUnit(unitId);
    if (!unit) return;

    let link = '';
    try {
      link = await Api.createShareLink(unitId);
    } catch (error) {
      toast(error.message, 'error');
      return;
    }

    const fb = 'https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent(link);

    const body = openModal({
      title: 'Share ' + unitLabel(unit),
      body:
        '<p class="modal-text">Anyone with this link can see the unit details and photos. ' +
        'Tenant and payment information is never included.</p>' +
        '<div class="copy-row"><input type="text" id="share-input" readonly value="' + esc(link) +
        '" aria-label="Unit share link"><button type="button" class="btn btn-primary" id="copy-share">Copy</button></div>' +
        '<div class="modal-actions">' +
        '<a class="btn btn-ghost" href="' + esc(fb) + '" target="_blank" rel="noopener">Facebook</a>' +
        (navigator.share ? '<button type="button" class="btn btn-ghost" id="native-share">More...</button>' : '') +
        '<a class="btn btn-ghost" href="' + esc(link) + '" target="_blank" rel="noopener">Preview</a>' +
        '<button type="button" class="btn btn-ghost" data-close-modal>Close</button></div>'
    });

    const input = body.querySelector('#share-input');

    body.querySelector('#copy-share').addEventListener('click', function () {
      input.select();
      const ok = function () { toast('Link copied.'); };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(link).then(ok, function () {
          document.execCommand('copy');
          ok();
        });
      } else {
        document.execCommand('copy');
        ok();
      }
    });

    const nativeBtn = body.querySelector('#native-share');
    if (nativeBtn) {
      nativeBtn.addEventListener('click', function () {
        navigator.share({ title: unitLabel(unit) + ' | AMCK Compound', url: link }).catch(function () {});
      });
    }
  }

  function openLightbox(urls, start) {
    let index = start || 0;
    let scale = 1;

    const el = document.createElement('div');
    el.className = 'lightbox';
    el.innerHTML =
      '<div class="lightbox-bar">' +
      '<button type="button" class="btn btn-light btn-sm" data-lb="out" aria-label="Zoom out">&minus;</button>' +
      '<button type="button" class="btn btn-light btn-sm" data-lb="reset">Reset</button>' +
      '<button type="button" class="btn btn-light btn-sm" data-lb="in" aria-label="Zoom in">+</button>' +
      '<button type="button" class="btn btn-light btn-sm" data-lb="close" aria-label="Close">&times;</button></div>' +
      (urls.length > 1
        ? '<button type="button" class="lightbox-nav lightbox-prev" data-lb="prev" aria-label="Previous photo">&lsaquo;</button>' +
          '<button type="button" class="lightbox-nav lightbox-next" data-lb="next" aria-label="Next photo">&rsaquo;</button>'
        : '') +
      '<div class="lightbox-stage"><img alt="Unit photo"></div>';

    const stage = el.querySelector('.lightbox-stage');
    const img = el.querySelector('img');

    function apply() {
      img.src = urls[index];
      img.style.width = scale === 1 ? 'auto' : (scale * 100) + '%';
      img.style.maxWidth = scale === 1 ? '100%' : 'none';
      img.style.maxHeight = scale === 1 ? 'calc(100vh - 72px)' : 'none';
      img.style.cursor = scale === 1 ? 'zoom-in' : 'grab';
      if (scale === 1) {
        stage.scrollLeft = 0;
        stage.scrollTop = 0;
      }
    }

    function setScale(next) {
      scale = Math.max(1, Math.min(5, next));
      apply();
    }

    function go(step) {
      index = (index + step + urls.length) % urls.length;
      scale = 1;
      apply();
    }

    function close() {
      document.removeEventListener('keydown', onKey, true);
      el.remove();
    }

    function onKey(e) {
      if (e.key === 'Escape') { e.stopPropagation(); close(); }
      else if (e.key === 'ArrowLeft' && urls.length > 1) go(-1);
      else if (e.key === 'ArrowRight' && urls.length > 1) go(1);
      else if (e.key === '+' || e.key === '=') setScale(scale + 0.5);
      else if (e.key === '-') setScale(scale - 0.5);
    }

    el.addEventListener('click', function (e) {
      const btn = e.target.closest('[data-lb]');
      if (btn) {
        const a = btn.dataset.lb;
        if (a === 'close') close();
        else if (a === 'in') setScale(scale + 0.5);
        else if (a === 'out') setScale(scale - 0.5);
        else if (a === 'reset') setScale(1);
        else if (a === 'prev') go(-1);
        else if (a === 'next') go(1);
        return;
      }
      if (e.target === stage) close();
    });

    img.addEventListener('dblclick', function () {
      setScale(scale === 1 ? 2.5 : 1);
    });

    el.addEventListener('wheel', function (e) {
      e.preventDefault();
      setScale(scale + (e.deltaY < 0 ? 0.25 : -0.25));
    }, { passive: false });

    // Drag to pan when zoomed in.
    let drag = null;
    stage.addEventListener('mousedown', function (e) {
      if (scale === 1) return;
      drag = { x: e.clientX, y: e.clientY, left: stage.scrollLeft, top: stage.scrollTop };
      e.preventDefault();
    });
    window.addEventListener('mousemove', function (e) {
      if (!drag || !el.isConnected) return;
      stage.scrollLeft = drag.left - (e.clientX - drag.x);
      stage.scrollTop = drag.top - (e.clientY - drag.y);
    });
    window.addEventListener('mouseup', function () { drag = null; });

    document.addEventListener('keydown', onKey, true);
    document.body.appendChild(el);
    apply();
  }

  function tenantHistoryTable(rows) {
    return (
      '<div class="table-wrap"><table><thead><tr><th>Tenant</th><th>Contact</th><th>Move-in</th><th>Move-out</th><th>Status</th></tr></thead><tbody>' +
      rows.map(function (t) {
        return '<tr><td>' + esc(t.name) + '</td><td>' + esc(t.mobile || '-') + '</td><td>' +
          fmtDate(t.moveInDate) + '</td><td>' +
          (t.moveOutDate ? fmtDate(t.moveOutDate) : '<span class="muted">Current</span>') +
          '</td><td>' + badge(t.status) + '</td></tr>';
      }).join('') +
      '</tbody></table></div>'
    );
  }

  async function openShareModal(unitId) {
    const unit = await Api.getUnit(unitId);
    if (!unit) return;

    let link = '';
    try {
      link = await Api.createShareLink(unitId);
    } catch (error) {
      toast(error.message, 'error');
      return;
    }

    const fb = 'https://www.facebook.com/sharer/sharer.php?u=' + encodeURIComponent(link);

    const body = openModal({
      title: 'Share ' + unitLabel(unit),
      body:
        '<p class="modal-text">Anyone with this link can see the unit details and photos. ' +
        'Tenant and payment information is never included.</p>' +
        '<div class="copy-row"><input type="text" id="share-input" readonly value="' + esc(link) +
        '" aria-label="Unit share link"><button type="button" class="btn btn-primary" id="copy-share">Copy</button></div>' +
        '<div class="modal-actions">' +
        '<a class="btn btn-ghost" href="' + esc(fb) + '" target="_blank" rel="noopener">Facebook</a>' +
        (navigator.share ? '<button type="button" class="btn btn-ghost" id="native-share">More...</button>' : '') +
        '<a class="btn btn-ghost" href="' + esc(link) + '" target="_blank" rel="noopener">Preview</a>' +
        '<button type="button" class="btn btn-ghost" data-close-modal>Close</button></div>'
    });

    const input = body.querySelector('#share-input');

    body.querySelector('#copy-share').addEventListener('click', function () {
      input.select();
      const ok = function () { toast('Link copied.'); };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(link).then(ok, function () {
          document.execCommand('copy');
          ok();
        });
      } else {
        document.execCommand('copy');
        ok();
      }
    });

    const nativeBtn = body.querySelector('#native-share');
    if (nativeBtn) {
      nativeBtn.addEventListener('click', function () {
        navigator.share({ title: unitLabel(unit) + ' | AMCK Compound', url: link }).catch(function () {});
      });
    }
  }

  async function openLinkModal(unitId) {
    const unit = await Api.getUnit(unitId);
    if (!unit) return;
    let link = '';
    try {
      link = await Api.generateProfileLink(unitId);
    } catch (error) {
      toast(error.message, 'error');
      return;
    }

    const body = openModal({
      title: 'Tenant Profile Link',
      body:
        '<p class="modal-text">Send this link to the tenant of <strong>' + esc(unitLabel(unit)) +
        '</strong>. It opens a read-only page with the unit, rent and payment information as of today.</p>' +
        '<div class="copy-row"><input type="text" id="link-input" readonly value="' + esc(link) +
        '" aria-label="Tenant profile link">' +
        '<button type="button" class="btn btn-primary" id="copy-link">Copy</button></div>' +
        '<div class="modal-actions"><a class="btn btn-ghost" href="' + esc(link) +
        '" target="_blank" rel="noopener">Preview</a>' +
        '<button type="button" class="btn btn-ghost" data-close-modal>Close</button></div>'
    });

    const input = body.querySelector('#link-input');
    body.querySelector('#copy-link').addEventListener('click', function () {
      input.select();
      const doneCopy = function () { toast('Link copied.'); };
      if (navigator.clipboard && navigator.clipboard.writeText) {
        navigator.clipboard.writeText(link).then(doneCopy, function () {
          document.execCommand('copy');
          doneCopy();
        });
      } else {
        document.execCommand('copy');
        doneCopy();
      }
    });
  }

  async function openUnitDetails(unitId, refresh) {
    const [unit, payments, photos, history] = await Promise.all([
      Api.getUnit(unitId),
      Api.getPayments(unitId),
      Api.getUnitPhotos(unitId).catch(function () { return []; }),
      Api.getTenantHistory(unitId).catch(function () { return []; })
    ]);
  if (!unit) return;
    const photoUrls = photos.map(function (p) { return Api.photoUrl(p.token); });
    const photosHtml = photoUrls.length
      ? '<div class="photo-grid">' + photoUrls.map(function (u, i) {
        return '<button type="button" class="photo-thumb" data-photo="' + i + '" aria-label="View photo ' + (i + 1) + '">' +
          '<img src="' + esc(u) + '" alt="Photo ' + (i + 1) + '" loading="lazy"></button>';
    }).join('') + '</div>'
    : '<p class="muted">No photos yet.</p>';
    const occupied = unit.occupancy === 'occupied';
    const tenants = unit.tenants && unit.tenants.length
      ? '<ul class="plain-list">' + unit.tenants.map(function (t) {
          return '<li><strong>' + esc(t.name) + '</strong><span>' + esc(t.mobile) + ' &middot; ' + esc(t.email) + '</span></li>';
        }).join('') + '</ul>'
      : '<p class="muted">No tenant assigned.</p>';

    const body = openModal({
      title: unitLabel(unit),
      wide: true,
      body:
        '<div class="detail-grid">' +
        '<div><span class="label">Occupancy</span>' + badge(occupied ? 'Occupied' : 'Vacant') + '</div>' +
        '<div><span class="label">Payment Status</span>' + badge(unit.paymentStatus) + '</div>' +
        '<div><span class="label">Rent Amount</span><strong>' + money(unit.rent) + '</strong></div>' +
        '<div><span class="label">Rent Schedule</span><strong>Every ' + ordinal(unit.dueDay) + ' of the month</strong></div>' +
        '<div><span class="label">Next Due Date</span><strong>' + fmtDate(unit.dueDate) + '</strong></div>' +
        '<div><span class="label">Outstanding Balance</span><strong>' + money(unit.balance) + '</strong></div>' +
        '<div><span class="label">Floors</span><strong>' + value(unit.floors) + '</strong></div>' +
        '<div><span class="label">Bedrooms</span><strong>' + value(unit.bedrooms) + '</strong></div>' +
        '<div><span class="label">Bathrooms</span><strong>' + value(unit.bathrooms) + '</strong></div>' +
        '</div>' +
        (unit.notes ? '<div class="detail-section"><h3>Additional Details</h3><p>' + esc(unit.notes) + '</p></div>' : '') +
        '<div class="detail-section"><h3>Photos</h3>' + photosHtml + '</div>' +
        '<div class="detail-section"><h3>Tenants</h3>' + tenants + '</div>' +
        '<div class="detail-section"><h3>Payment History</h3>' +
        (payments.length ? paymentsTable(payments) : '<p class="muted">No payments recorded yet.</p>') + '</div>' +
        '<div class="detail-section"><h3>Tenant History</h3>' +
        (history.length ? tenantHistoryTable(history) : '<p class="muted">No tenant history yet.</p>') + '</div>' +
        '<div class="modal-actions">' +
        (occupied && unit.paymentStatus !== 'Paid' ? '<button type="button" class="btn btn-primary" data-detail="pay">Mark as Paid</button>' : '') +
        (occupied ? '<button type="button" class="btn btn-ghost" data-detail="link">Generate Tenant Link</button>' : '') +
        '<button type="button" class="btn btn-ghost" data-detail="share">Share</button>' +
        '<button type="button" class="btn btn-ghost" data-close-modal>Close</button></div>'
    });

    const payBtn = body.querySelector('[data-detail="pay"]');
    const linkBtn = body.querySelector('[data-detail="link"]');
    if (payBtn) {
      payBtn.addEventListener('click', function () {
        markPaidFlow(unitId, async function () {
          if (refresh) await refresh();
          await openUnitDetails(unitId, refresh);
        });
      });
    }
    if (linkBtn) {
      linkBtn.addEventListener('click', function () {
        openLinkModal(unitId);
      });
    }
    const shareBtn = body.querySelector('[data-detail="share"]');
    if (shareBtn) {
      shareBtn.addEventListener('click', function () {
      openShareModal(unitId);
    });
    }

    body.querySelectorAll('[data-photo]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        openLightbox(photoUrls, Number(btn.dataset.photo));
      });
    });
  }

  function initDashboard() {
    const grid = document.getElementById('stats-grid');
    const unpaidList = document.getElementById('unpaid-list');
    const unpaidTotal = document.getElementById('unpaid-total');

    async function render() {
      const [stats, allUnits] = await Promise.all([Api.getStats(), Api.getUnits()]);
      document.getElementById('dashboard-subtitle').textContent =
        'Overview for ' + new Date().toLocaleDateString('en-US', { month: 'long', year: 'numeric' });

      const cards = [
        { label: 'Total Units',     raw: stats.total,    text: stats.total,           tone: 'blue'  },
        { label: 'Occupied Units',  raw: stats.occupied, text: stats.occupied,        tone: 'cyan'  },
        { label: 'Vacant Units',    raw: stats.vacant,   text: stats.vacant,          tone: 'cyan'  },
        { label: 'Paid This Month', raw: stats.paid,     text: stats.paid,            tone: 'green' },
        { label: 'Overdue',         raw: stats.overdue,  text: stats.overdue,         tone: 'red'   },
        { label: 'Expected Rent',   raw: stats.expected, text: money(stats.expected),  tone: 'green' },
        { label: 'Collected',       raw: stats.collected, text: money(stats.collected), tone: 'green' }
      ];

      grid.innerHTML = cards.map(function (c) {
        const tone = Number(c.raw) > 0 ? c.tone : 'gray';
        return '<article class="stat-card stat-' + tone + '"><span class="stat-label">' +
          esc(c.label) + '</span><strong class="stat-value">' + esc(c.text) + '</strong></article>';
      }).join('');

      const units = allUnits
        .filter(function (u) { return Number(u.balance) > 0; })
        .sort(function (a, b) { return Number(b.balance) - Number(a.balance); });

      const total = units.reduce(function (sum, u) { return sum + Number(u.balance); }, 0);
      unpaidTotal.textContent = units.length ? 'Total outstanding: ' + money(total) : '';

      if (!units.length) {
        unpaidList.innerHTML = emptyState('No unpaid balances', 'Units with overdue rent will appear here.');
        return;
      }

      unpaidList.innerHTML =
        '<div class="table-wrap"><table><thead><tr><th>Unit</th><th>Tenants</th><th class="num">Rent</th><th class="num">Unpaid Months</th><th>Oldest Due Date</th><th class="num">Balance</th><th></th></tr></thead><tbody>' +
        units.map(function (u) {
          return '<tr data-id="' + esc(u.id) + '">' +
            '<td><button type="button" class="link-btn" data-action="view">' + esc(unitLabel(u)) + '</button></td>' +
            '<td>' + tenantNames(u) + '</td>' +
            '<td class="num">' + money(u.rent) + '</td>' +
            '<td class="num">' + esc(u.cyclesDue) + '</td>' +
            '<td>' + fmtDate(u.dueDate) + '</td>' +
            '<td class="num"><strong>' + money(u.balance) + '</strong></td>' +
            '<td class="actions"><button type="button" class="btn btn-sm btn-primary" data-action="pay">Mark as Paid</button></td></tr>';
        }).join('') +
        '</tbody></table></div>';
    }

    unpaidList.addEventListener('click', function (e) {
      const btn = e.target.closest('[data-action]');
      if (!btn) return;
      const id = btn.closest('tr').dataset.id;
      if (btn.dataset.action === 'view') openUnitDetails(id, render);
      if (btn.dataset.action === 'pay') markPaidFlow(id, render);
    });

    render();
  }

  async function openUnitForm(unitId, done) {
    const MAX_PHOTOS = 8;
    const editing = unitId ? await Api.getUnit(unitId) : null;
    const existing = editing ? await Api.getUnitPhotos(unitId).catch(function () { return []; }) : [];
    const pending = [];
    const removeIds = new Set();

    const body = openModal({
      title: editing ? 'Edit Unit' : 'Add Unit',
      body:
        '<form class="form" id="unit-form">' +
        '<div class="form-grid">' +
        '<label class="field"><span>Unit Number (1-99)</span><input name="number" required maxlength="2" inputmode="numeric" pattern="[0-9]{1,2}" title="Enter a number from 1 to 99"></label>' +
        '<label class="field"><span>Floors</span><input name="floors" type="number" min="0" step="1"></label>' +
        '<label class="field"><span>Bedrooms</span><input name="bedrooms" type="number" min="0" step="1"></label>' +
        '<label class="field"><span>Bathrooms</span><input name="bathrooms" type="number" min="0" step="1"></label>' +
        (!editing
          ? '<label class="field"><span>Monthly Rent (P)</span><input name="rent" type="number" min="0" step="any" required></label>' +
            '<label class="field"><span>Due Day of the Month</span><input name="dueDay" type="number" min="1" max="31" step="1" required></label>' +
            '<label class="field"><span>Occupancy</span><select name="occupancy"><option value="vacant">Vacant</option><option value="occupied">Occupied</option></select></label>'
          : '') +
        '</div>' +
        '<div class="field"><span>Photos</span>' +
        '<div class="photo-grid" id="photo-grid"></div>' +
        '<div class="photo-actions"><button type="button" class="btn btn-ghost btn-sm" id="photo-upload">Upload Photo</button>' +
        '<input type="file" id="photo-input" accept="image/*" multiple hidden></div>' +
        '<small>Up to ' + MAX_PHOTOS + ' photos. They are resized automatically.</small></div>' +
        '<label class="field"><span>Additional Details</span><textarea name="notes" rows="3" maxlength="300" placeholder="Other details about this unit"></textarea></label>' +
        '<p class="form-error" role="alert" hidden></p>' +
        '<div class="modal-actions"><button type="button" class="btn btn-ghost" data-close-modal>Cancel</button><button type="submit" class="btn btn-primary">' +
        (editing ? 'Save Changes' : 'Add Unit') + '</button></div>' +
        '</form>'
    });

    const form = body.querySelector('#unit-form');
    const grid = body.querySelector('#photo-grid');
    const uploadBtn = body.querySelector('#photo-upload');
    const fileInput = body.querySelector('#photo-input');

    if (editing) {
      form.elements.number.value = editing.number;
      form.elements.floors.value = editing.floors === null ? '' : editing.floors;
      form.elements.bedrooms.value = editing.bedrooms === null ? '' : editing.bedrooms;
      form.elements.bathrooms.value = editing.bathrooms === null ? '' : editing.bathrooms;
      form.elements.notes.value = editing.notes || '';
    }

    function photoCount() {
      return existing.filter(function (p) { return !removeIds.has(p.id); }).length + pending.length;
    }

    function renderPhotos() {
      const items = [];
      existing.forEach(function (p) {
        if (!removeIds.has(p.id)) items.push({ kind: 'old', key: p.id, src: Api.photoUrl(p.token) });
      });
      pending.forEach(function (p, i) {
        items.push({ kind: 'new', key: i, src: p.dataUrl });
      });

      grid.innerHTML = items.length
        ? items.map(function (it) {
            return '<figure class="photo-item"><img src="' + esc(it.src) + '" alt="Unit photo">' +
              '<button type="button" class="btn btn-sm btn-danger-soft" data-kind="' + it.kind +
              '" data-key="' + it.key + '">Delete Photo</button></figure>';
          }).join('')
        : '<p class="muted">No photos yet.</p>';

      uploadBtn.disabled = items.length >= MAX_PHOTOS;
    }

    uploadBtn.addEventListener('click', function () { fileInput.click(); });

    fileInput.addEventListener('change', async function () {
      const files = Array.from(fileInput.files);
      fileInput.value = '';

      for (const file of files) {
        if (photoCount() >= MAX_PHOTOS) {
          showFormError(form, 'You can add up to ' + MAX_PHOTOS + ' photos.');
          break;
        }
        try {
          pending.push({ dataUrl: await Api.prepareImage(file) });
        } catch (error) {
          showFormError(form, error.message);
        }
      }
      renderPhotos();
    });

    grid.addEventListener('click', function (e) {
      const btn = e.target.closest('button[data-kind]');
      if (!btn) return;
      if (btn.dataset.kind === 'old') removeIds.add(Number(btn.dataset.key));
      else pending.splice(Number(btn.dataset.key), 1);
      renderPhotos();
    });

    renderPhotos();

    bindForm(form, async function () {
      const data = Object.fromEntries(new FormData(form).entries());
      let id = unitId;

      try {
        if (editing) {
          await Api.updateUnit(unitId, data);
        } else {
          const created = await Api.addUnit(data);
          id = created.id;
        }
      } catch (error) {
        showFormError(form, error.message);
        return;
      }

      try {
        if (removeIds.size) await Api.deleteUnitPhotos(Array.from(removeIds));
        for (const p of pending) await Api.uploadUnitPhoto(id, p.dataUrl);
        toast(editing ? 'Unit updated.' : 'Unit added.');
      } catch (error) {
        toast('Unit saved, but a photo failed: ' + error.message, 'error');
      }

      closeModal();
      if (done) await done();
    });
  }

  async function confirmDeleteUnits(ids, done) {
    let label = ids.length + ' units';
    if (ids.length === 1) {
      const unit = await Api.getUnit(ids[0]);
      if (unit) label = unitLabel(unit);
    }

    confirmDialog({
      title: 'Delete Unit' + (ids.length > 1 ? 's' : ''),
      message: 'Delete <strong>' + esc(label) + '</strong>? This cannot be undone.',
      confirmText: 'Delete',
      danger: true,
      onConfirm: async function () {
        try {
          await Api.deleteUnits(ids);
          toast(ids.length > 1 ? 'Units deleted.' : 'Unit deleted.');
          if (done) await done();
        } catch (error) {
          toast(error.message, 'error');
        }
      }
    });
  }

  function initUnits() {
    const state = { search: '', filter: 'all', selected: new Set() };
    const list = document.getElementById('units-list');
    const bulkBtn = document.getElementById('bulk-delete');

    function updateBulk() {
      const count = state.selected.size;
      bulkBtn.disabled = count === 0;
      bulkBtn.textContent = count ? 'Delete Selected (' + count + ')' : 'Delete Selected';
      const selectAll = document.getElementById('select-all');
      if (selectAll) {
        const boxes = list.querySelectorAll('.row-check:not(:disabled)');
        selectAll.checked = boxes.length > 0 && Array.prototype.every.call(boxes, function (b) { return b.checked; });
        selectAll.disabled = boxes.length === 0;
      }
    }

    async function render() {
      const all = await Api.getUnits();
      const term = state.search.trim().toLowerCase();
      const vacantIds = all.filter(function (u) { return u.occupancy === 'vacant'; }).map(function (u) { return u.id; });
      state.selected = new Set(Array.from(state.selected).filter(function (id) { return vacantIds.indexOf(id) !== -1; }));

      const rows = all.filter(function (u) {
        const matchText = !term ||
          String(u.number).toLowerCase().indexOf(term) !== -1 ||
          (u.tenants && u.tenants.some(function (t) { return t.name.toLowerCase().indexOf(term) !== -1; }));
        const f = state.filter;
        let matchFilter = true;
        if (f === 'occupied' || f === 'vacant') matchFilter = u.occupancy === f;
        else if (f !== 'all') matchFilter = String(u.paymentStatus || '').toLowerCase() === f;
        return matchText && matchFilter;
      });

      let table = '';
      if (rows.length) {
        table =
          '<div class="table-wrap"><table><thead><tr>' +
          '<th><input type="checkbox" id="select-all" aria-label="Select all vacant units"></th>' +
          '<th>Unit</th><th>Occupancy</th><th>Tenants</th><th class="num">Rent</th><th>Next Due</th><th>Payment</th><th></th></tr></thead><tbody>' +
          rows.map(function (u) {
            const vacant = u.occupancy === 'vacant';
            let payAction = '';

            if (!vacant) {
              payAction = u.paymentStatus === 'Paid'
                ? '<button type="button" class="btn btn-sm btn-soft" disabled>Paid</button>'
                : '<button type="button" class="btn btn-sm btn-primary" data-action="pay">Mark as Paid</button>';
            }
            return '<tr data-id="' + esc(u.id) + '">' +
              '<td><input type="checkbox" class="row-check" aria-label="Select ' + esc(unitLabel(u)) + '"' +
              (vacant ? '' : ' disabled title="Only vacant units can be deleted"') +
              (state.selected.has(u.id) ? ' checked' : '') + '></td>' +
              '<td><button type="button" class="link-btn" data-action="view">' + esc(unitLabel(u)) + '</button></td>' +
              '<td><select class="pill-select ' + esc(u.occupancy) + '" data-action="occupancy" aria-label="Occupancy of ' + esc(unitLabel(u)) + '">' +
              '<option value="occupied"' + (vacant ? '' : ' selected') + '>Occupied</option>' +
              '<option value="vacant"' + (vacant ? ' selected' : '') + '>Vacant</option></select></td>' +
              '<td>' + tenantNames(u) + '</td>' +
              '<td class="num">' + money(u.rent) + '</td>' +
              '<td>' + fmtDate(u.dueDate) + '</td>' +
              '<td>' + badge(u.paymentStatus) + (Number(u.balance) > 0 ? '<span class="cell-note">' + money(u.balance) + ' unpaid</span>' : '') + '</td>' +
              '<td class="actions">' + payAction +
              '<button type="button" class="btn btn-sm btn-ghost" data-action="edit">Edit</button>' +
              '<button type="button" class="btn btn-sm btn-danger-soft" data-action="delete"' + (vacant ? '' : ' disabled title="Only vacant units can be deleted"') + '>Delete</button>' +
              '</td></tr>';
          }).join('') +
          '</tbody></table></div>';
      } else {
        table = all.length
          ? emptyState('No matching units', 'Try a different search or filter.')
          : emptyState('No units yet', 'Add your first unit to get started.');
      }

      list.innerHTML = table;
      updateBulk();
    }

    async function changeOccupancy(select) {
      const id = select.closest('tr').dataset.id;
      const unit = await Api.getUnit(id);
      if (!unit) return;
      const target = select.value;

      if (target === 'vacant' && unit.tenants && unit.tenants.length) {
        confirmDialog({
          title: 'Set as Vacant',
          message: 'Setting <strong>' + esc(unitLabel(unit)) + '</strong> as vacant will remove its ' +
            unit.tenants.length + ' assigned tenant' + (unit.tenants.length > 1 ? 's' : '') +
            ' and clear its due date. Continue?',
          confirmText: 'Set Vacant',
          danger: true,
          onConfirm: async function () {
            try {
              await Api.setOccupancy(id, 'vacant');
              toast(unitLabel(unit) + ' is now vacant.');
            } catch (error) {
              toast(error.message, 'error');
            }
            await render();
          },
          onCancel: function () {
            render();
          }
        });
        return;
      }

      try {
        await Api.setOccupancy(id, target);
        toast(unitLabel(unit) + ' is now ' + target + '.');
      } catch (error) {
        toast(error.message, 'error');
      }
      await render();
    }

    list.addEventListener('click', function (e) {
      const btn = e.target.closest('button[data-action]');
      if (!btn || btn.disabled) return;
      const row = btn.closest('tr');
      const id = row ? row.dataset.id : null;
      switch (btn.dataset.action) {
        case 'add': openUnitForm(null, render); break;
        case 'view': openUnitDetails(id, render); break;
        case 'pay': markPaidFlow(id, render); break;
        case 'link': openLinkModal(id); break;
        case 'edit': openUnitForm(id, render); break;
        case 'delete': confirmDeleteUnits([id], render); break;
      }
    });

    list.addEventListener('change', function (e) {
      const target = e.target;
      if (target.classList.contains('row-check')) {
        const id = target.closest('tr').dataset.id;
        if (target.checked) state.selected.add(id);
        else state.selected.delete(id);
        updateBulk();
      } else if (target.id === 'select-all') {
        list.querySelectorAll('.row-check:not(:disabled)').forEach(function (box) {
          box.checked = target.checked;
          const id = box.closest('tr').dataset.id;
          if (target.checked) state.selected.add(id);
          else state.selected.delete(id);
        });
        updateBulk();
      } else if (target.dataset.action === 'occupancy') {
        changeOccupancy(target);
      }
    });

    document.getElementById('unit-search').addEventListener('input', function (e) {
      state.search = e.target.value;
      render();
    });

    document.getElementById('unit-filter').addEventListener('change', function (e) {
      state.filter = e.target.value;
      render();
    });

    document.getElementById('add-unit').addEventListener('click', function () {
      openUnitForm(null, render);
    });

    bulkBtn.addEventListener('click', function () {
      confirmDeleteUnits(Array.from(state.selected), render);
    });

    render();
  }

  async function openTenantForm(tenantId, done) {
    const [editing, units] = await Promise.all([
      tenantId ? Api.getTenant(tenantId) : Promise.resolve(null),
      Api.getUnits()
    ]);

    if (!units.length) {
      openModal({
        title: 'Add Tenant',
        body:
          '<p class="modal-text">Add a unit first before assigning tenants.</p>' +
          '<div class="modal-actions"><button type="button" class="btn btn-ghost" data-close-modal>Close</button><a class="btn btn-primary" href="units.html">Go to Units</a></div>'
      });
      return;
    }

    const body = openModal({
      title: editing ? 'Edit Tenant' : 'Add Tenant',
      body:
        '<form class="form" id="tenant-form">' +
        '<label class="field"><span>Full Name</span><input name="name" required maxlength="80"></label>' +
        '<div class="form-grid">' +
        '<label class="field"><span>Mobile Number</span><input name="mobile" type="tel" required maxlength="20"></label>' +
        '<label class="field"><span>Email</span><input name="email" type="email" required maxlength="80"></label>' +
        '</div>' +
        '<label class="field"><span>Assigned Unit</span><select name="unitId" required>' +
        '<option value="">Select a unit</option>' +
        units.map(function (u) {
          return '<option value="' + esc(u.id) + '">' + esc(unitLabel(u)) + ' (' + (u.occupancy === 'occupied' ? 'Occupied' : 'Vacant') + ')</option>';
        }).join('') +
        '</select><small>Assigning a tenant to a vacant unit marks it as occupied.</small></label>' +
        '<p class="form-error" role="alert" hidden></p>' +
        '<div class="modal-actions"><button type="button" class="btn btn-ghost" data-close-modal>Cancel</button><button type="submit" class="btn btn-primary">' +
        (editing ? 'Save Changes' : 'Add Tenant') + '</button></div>' +
        '</form>'
    });

    const form = body.querySelector('#tenant-form');
    if (editing) {
      form.elements.name.value = editing.name;
      form.elements.mobile.value = editing.mobile;
      form.elements.email.value = editing.email;
      form.elements.unitId.value = editing.unitId;
    }

    bindForm(form, async function () {
      const data = Object.fromEntries(new FormData(form).entries());
      try {
        if (editing) {
          await Api.updateTenant(tenantId, data);
          toast('Tenant updated.');
        } else {
          await Api.addTenant(data);
          toast('Tenant added.');
        }
        closeModal();
        if (done) await done();
      } catch (error) {
        showFormError(form, error.message);
      }
    });
  }


  async function confirmDeleteUnits(ids, done) {
    let label = ids.length + ' units';
    if (ids.length === 1) {
      const unit = await Api.getUnit(ids[0]);
      if (unit) label = unitLabel(unit);
    }

    confirmDialog({
      title: 'Delete Unit' + (ids.length > 1 ? 's' : ''),
      message: 'Delete <strong>' + esc(label) + '</strong>? This cannot be undone.',
      confirmText: 'Delete',
      danger: true,
      onConfirm: async function () {
        try {
          await Api.deleteUnits(ids);
          toast(ids.length > 1 ? 'Units deleted.' : 'Unit deleted.');
          if (done) await done();
        } catch (error) {
          toast(error.message, 'error');
        }
      }
    });
  }

  function initUnits() {
    const state = { search: '', filter: 'all', selected: new Set() };
    const list = document.getElementById('units-list');
    const bulkBtn = document.getElementById('bulk-delete');

    function updateBulk() {
      const count = state.selected.size;
      bulkBtn.disabled = count === 0;
      bulkBtn.textContent = count ? 'Delete Selected (' + count + ')' : 'Delete Selected';
      const selectAll = document.getElementById('select-all');
      if (selectAll) {
        const boxes = list.querySelectorAll('.row-check:not(:disabled)');
        selectAll.checked = boxes.length > 0 && Array.prototype.every.call(boxes, function (b) { return b.checked; });
        selectAll.disabled = boxes.length === 0;
      }
    }

    async function render() {
      const all = await Api.getUnits();
      const term = state.search.trim().toLowerCase();
      const vacantIds = all.filter(function (u) { return u.occupancy === 'vacant'; }).map(function (u) { return u.id; });
      state.selected = new Set(Array.from(state.selected).filter(function (id) { return vacantIds.indexOf(id) !== -1; }));

      const rows = all.filter(function (u) {
        const matchText = !term ||
          String(u.number).toLowerCase().indexOf(term) !== -1 ||
          (u.tenants && u.tenants.some(function (t) { return t.name.toLowerCase().indexOf(term) !== -1; }));
        const f = state.filter;
        let matchFilter = true;
        if (f === 'occupied' || f === 'vacant') matchFilter = u.occupancy === f;
        else if (f !== 'all') matchFilter = String(u.paymentStatus || '').toLowerCase() === f;
        return matchText && matchFilter;
      });

      let table = '';
      if (rows.length) {
        table =
          '<div class="table-wrap"><table><thead><tr>' +
          '<th><input type="checkbox" id="select-all" aria-label="Select all vacant units"></th>' +
          '<th>Unit</th><th>Occupancy</th><th>Tenants</th><th class="num">Rent</th><th>Next Due</th><th>Payment</th><th></th></tr></thead><tbody>' +
          rows.map(function (u) {
            const vacant = u.occupancy === 'vacant';
            let payAction = '';

            if (!vacant) {
              payAction = u.paymentStatus === 'Paid'
                ? '<button type="button" class="btn btn-sm btn-soft" disabled>Paid</button>'
                : '<button type="button" class="btn btn-sm btn-primary" data-action="pay">Mark as Paid</button>';
            }
            return '<tr data-id="' + esc(u.id) + '">' +
              '<td><input type="checkbox" class="row-check" aria-label="Select ' + esc(unitLabel(u)) + '"' +
              (vacant ? '' : ' disabled title="Only vacant units can be deleted"') +
              (state.selected.has(u.id) ? ' checked' : '') + '></td>' +
              '<td><button type="button" class="link-btn" data-action="view">' + esc(unitLabel(u)) + '</button></td>' +
              '<td><select class="pill-select ' + esc(u.occupancy) + '" data-action="occupancy" aria-label="Occupancy of ' + esc(unitLabel(u)) + '">' +
              '<option value="occupied"' + (vacant ? '' : ' selected') + '>Occupied</option>' +
              '<option value="vacant"' + (vacant ? ' selected' : '') + '>Vacant</option></select></td>' +
              '<td>' + tenantNames(u) + '</td>' +
              '<td class="num">' + money(u.rent) + '</td>' +
              '<td>' + fmtDate(u.dueDate) + '</td>' +
              '<td>' + badge(u.paymentStatus) + (Number(u.balance) > 0 ? '<span class="cell-note">' + money(u.balance) + ' unpaid</span>' : '') + '</td>' +
              '<td class="actions">' + payAction +
              '<button type="button" class="btn btn-sm btn-ghost" data-action="edit">Edit</button>' +
              '<button type="button" class="btn btn-sm btn-danger-soft" data-action="delete"' + (vacant ? '' : ' disabled title="Only vacant units can be deleted"') + '>Delete</button>' +
              '</td></tr>';
          }).join('') +
          '</tbody></table></div>';
      } else {
        table = all.length
          ? emptyState('No matching units', 'Try a different search or filter.')
          : emptyState('No units yet', 'Add your first unit to get started.');
      }

      list.innerHTML = table;
      updateBulk();
    }

    async function changeOccupancy(select) {
      const id = select.closest('tr').dataset.id;
      const unit = await Api.getUnit(id);
      if (!unit) return;
      const target = select.value;

      if (target === 'vacant' && unit.tenants && unit.tenants.length) {
        confirmDialog({
          title: 'Set as Vacant',
          message: 'Setting <strong>' + esc(unitLabel(unit)) + '</strong> as vacant will remove its ' +
            unit.tenants.length + ' assigned tenant' + (unit.tenants.length > 1 ? 's' : '') +
            ' and clear its due date. Continue?',
          confirmText: 'Set Vacant',
          danger: true,
          onConfirm: async function () {
            try {
              await Api.setOccupancy(id, 'vacant');
              toast(unitLabel(unit) + ' is now vacant.');
            } catch (error) {
              toast(error.message, 'error');
            }
            await render();
          },
          onCancel: function () {
            render();
          }
        });
        return;
      }

      try {
        await Api.setOccupancy(id, target);
        toast(unitLabel(unit) + ' is now ' + target + '.');
      } catch (error) {
        toast(error.message, 'error');
      }
      await render();
    }

    list.addEventListener('click', function (e) {
      const btn = e.target.closest('button[data-action]');
      if (!btn || btn.disabled) return;
      const row = btn.closest('tr');
      const id = row ? row.dataset.id : null;
      switch (btn.dataset.action) {
        case 'add': openUnitForm(null, render); break;
        case 'view': openUnitDetails(id, render); break;
        case 'pay': markPaidFlow(id, render); break;
        case 'link': openLinkModal(id); break;
        case 'edit': openUnitForm(id, render); break;
        case 'delete': confirmDeleteUnits([id], render); break;
      }
    });

    list.addEventListener('change', function (e) {
      const target = e.target;
      if (target.classList.contains('row-check')) {
        const id = target.closest('tr').dataset.id;
        if (target.checked) state.selected.add(id);
        else state.selected.delete(id);
        updateBulk();
      } else if (target.id === 'select-all') {
        list.querySelectorAll('.row-check:not(:disabled)').forEach(function (box) {
          box.checked = target.checked;
          const id = box.closest('tr').dataset.id;
          if (target.checked) state.selected.add(id);
          else state.selected.delete(id);
        });
        updateBulk();
      } else if (target.dataset.action === 'occupancy') {
        changeOccupancy(target);
      }
    });

    document.getElementById('unit-search').addEventListener('input', function (e) {
      state.search = e.target.value;
      render();
    });

    document.getElementById('unit-filter').addEventListener('change', function (e) {
      state.filter = e.target.value;
      render();
    });

    document.getElementById('add-unit').addEventListener('click', function () {
      openUnitForm(null, render);
    });

    bulkBtn.addEventListener('click', function () {
      confirmDeleteUnits(Array.from(state.selected), render);
    });

    render();
  }

  
async function openTenantForm(tenantId, done) {
  const [editing, units] = await Promise.all([
    tenantId ? Api.getTenant(tenantId) : Promise.resolve(null),
    Api.getUnits()
  ]);

  if (!units.length) {
    openModal({
      title: 'Add Tenant',
      body:
        '<p class="modal-text">Add a unit first before assigning tenants.</p>' +
        '<div class="modal-actions"><button type="button" class="btn btn-ghost" data-close-modal>Close</button><a class="btn btn-primary" href="units.html">Go to Units</a></div>'
    });
    return;
  }

  const body = openModal({
    title: editing ? 'Edit Tenant' : 'Add Tenant',
    body:
      '<form class="form" id="tenant-form">' +
      '<label class="field"><span>Full Name</span><input name="name" required maxlength="80"></label>' +
      '<div class="form-grid">' +
      '<label class="field"><span>Mobile Number</span><input name="mobile" type="tel" required maxlength="20"></label>' +
      '<label class="field"><span>Email</span><input name="email" type="email" required maxlength="80"></label>' +
      '</div>' +
      '<label class="field"><span>Assigned Unit</span><select name="unitId" required>' +
      '<option value="">Select a unit</option>' +
      units.map(function (u) {
        return '<option value="' + esc(u.id) + '">' + esc(unitLabel(u)) + ' (' +
          (u.occupancy === 'occupied' ? 'Occupied' : 'Vacant') + ')</option>';
      }).join('') +
      '</select><small>Assigning a tenant to a vacant unit marks it as occupied.</small></label>' +
      '<div class="form-grid">' +
      '<label class="field"><span>Monthly Rent (P)</span><input name="rent" type="number" min="0" step="0.01" required></label>' +
      '<label class="field"><span>Due Day of the Month</span><input name="dueDay" type="number" min="1" max="31" step="1" required></label>' +
      '</div>' +
      '<p class="form-error" role="alert" hidden></p>' +
      '<div class="modal-actions"><button type="button" class="btn btn-ghost" data-close-modal>Cancel</button><button type="submit" class="btn btn-primary">' +
      (editing ? 'Save Changes' : 'Add Tenant') + '</button></div>' +
      '</form>'
  });

  const form = body.querySelector('#tenant-form');

  if (editing) {
    form.elements.name.value = editing.name || '';
    form.elements.mobile.value = editing.mobile || '';
    form.elements.email.value = editing.email || '';
    form.elements.unitId.value = editing.unitId || '';
    form.elements.rent.value = editing.rent ?? editing.monthlyRent ?? '';
    form.elements.dueDay.value = editing.dueDay || 1;
  } else {
    form.elements.dueDay.value = 1;
  }

  bindForm(form, async function () {
    const data = Object.fromEntries(new FormData(form).entries());

    try {
      if (editing) {
        await Api.updateTenant(tenantId, data);
        toast('Tenant updated.');
      } else {
        await Api.addTenant(data);
        toast('Tenant added.');
      }

      closeModal();
      if (done) await done();
    } catch (error) {
      showFormError(form, error.message);
    }
  });
}

  async function openTenantDetails(tenantId, done) {
    const tenant = await Api.getTenant(tenantId);
    if (!tenant) return;

    const body = openModal({
      title: tenant.name,
      body:
        '<div class="detail-grid">' +
        '<div><span class="label">Unit</span><strong>Unit ' + esc(tenant.unitNumber) + '</strong></div>' +
        '<div><span class="label">Payment Status</span>' + badge(tenant.paymentStatus) + '</div>' +
        '<div><span class="label">Mobile Number</span><strong>' + esc(tenant.mobile) + '</strong></div>' +
        '<div><span class="label">Email</span><strong>' + esc(tenant.email) + '</strong></div>' +
        '</div>' +
        '<div class="modal-actions">' +
        '<button type="button" class="btn btn-danger-soft" data-tenant="delete">Delete</button>' +
        '<button type="button" class="btn btn-ghost" data-tenant="edit">Edit</button>' +
        '<button type="button" class="btn btn-ghost" data-close-modal>Close</button></div>'
    });

    body.querySelector('[data-tenant="edit"]').addEventListener('click', function () {
      openTenantForm(tenantId, done);
    });

    body.querySelector('[data-tenant="delete"]').addEventListener('click', function () {
      const overdue = tenant.paymentStatus === 'Overdue';

      confirmDialog({
        title: overdue ? 'Delete Overdue Tenant' : 'Delete Tenant',
        message: overdue
          ? '<strong>' + esc(tenant.name) + '</strong> in <strong>Unit ' + esc(tenant.unitNumber) +
            '</strong> still has an <strong>overdue rent payment</strong>.<br><br>' +
            'Are you sure you want to delete this tenant? The unpaid balance will no longer be tracked under this unit.'
          : 'Delete <strong>' + esc(tenant.name) + '</strong>? This cannot be undone.',
        confirmText: overdue ? 'Delete Anyway' : 'Delete',
        danger: true,
        onConfirm: async function () {
          try {
            await Api.deleteTenant(tenantId);
            toast('Tenant deleted.');
            if (done) await done();
          } catch (error) {
            toast(error.message, 'error');
          }
        }
      });
    });
  }

  function initTenants() {
    const list = document.getElementById('tenants-list');
    const state = { search: '' };

    async function render() {
      const all = await Api.getTenants();
      const term = state.search.trim().toLowerCase();
      const rows = all.filter(function (t) {
        return !term || String(t.name).toLowerCase().indexOf(term) !== -1;
      });

      let content = '';
      if (rows.length) {
        content = '<div class="list">' + rows.map(function (t) {
          return '<button type="button" class="list-row" data-id="' + esc(t.id) + '">' +
            '<span class="avatar" aria-hidden="true">' + esc(String(t.name).charAt(0).toUpperCase()) + '</span>' +
            '<span class="grow">' + esc(t.name) + '</span>' +
            badge(t.paymentStatus) + '</button>';
        }).join('') + '</div>';
      } else {
        content = all.length
          ? emptyState('No matching tenants', 'Try a different search.')
          : emptyState('No tenants yet', 'Add a tenant and assign them to a unit.');
      }

      list.innerHTML = content;
    }

    list.addEventListener('click', function (e) {
      const row = e.target.closest('.list-row');
      if (row) openTenantDetails(row.dataset.id, render);
    });

    document.getElementById('add-tenant').addEventListener('click', function () {
    openTenantForm(null, render);
});
    document.getElementById('tenant-search').addEventListener('input', function (e) {
    state.search = e.target.value;
    render();
});

render();
  }

  async function openRentForm(unitId, done) {
    const unit = await Api.getUnit(unitId);
    if (!unit) return;

    const body = openModal({
      title: 'Edit Rent \u00b7 ' + unitLabel(unit),
      body:
        '<form class="form" id="rent-form">' +
        '<div class="form-grid">' +
        '<label class="field"><span>Rent Amount (P)</span><input name="rent" type="number" min="0" step="any" required></label>' +
        '<label class="field"><span>Due Day of the Month</span><input name="dueDay" type="number" min="1" max="31" step="1" required></label>' +
        '</div>' +
        '<label class="field"><span>Next Due Date</span><input name="dueDate" type="date"><small>Changing the next due date also updates the due day.</small></label>' +
        '<p class="form-error" role="alert" hidden></p>' +
        '<div class="modal-actions"><button type="button" class="btn btn-ghost" data-close-modal>Cancel</button><button type="submit" class="btn btn-primary">Save Changes</button></div>' +
        '</form>'
    });

    const form = body.querySelector('#rent-form');
    form.elements.rent.value = unit.rent;
    form.elements.dueDay.value = unit.dueDay;
    form.elements.dueDate.value = unit.dueDate || '';

    bindForm(form, async function () {
      try {
        await Api.updateRent(unitId, Object.fromEntries(new FormData(form).entries()));
        toast('Rent details updated.');
        closeModal();
        if (done) await done();
      } catch (error) {
        showFormError(form, error.message);
      }
    });
  }

  function initPayments() {
    const list = document.getElementById('payments-list');
    const state = { search: '', filter: 'all' };

    async function render() {
      const term = state.search.trim().toLowerCase();
      const allUnits = await Api.getUnits();
      const occupied = allUnits.filter(function (u) { return u.occupancy === 'occupied'; });
      const rows = occupied.filter(function (u) {
        const matchText = !term ||
          String(u.number).toLowerCase().indexOf(term) !== -1 ||
          (u.tenants && u.tenants.some(function (t) { return t.name.toLowerCase().indexOf(term) !== -1; }));
        const matchFilter = state.filter === 'all' || String(u.paymentStatus || '').toLowerCase() === state.filter;
        return matchText && matchFilter;
      });

      if (!rows.length) {
        list.innerHTML = occupied.length
          ? emptyState('No matching units', 'Try a different search or filter.')
          : emptyState('No occupied units', 'Occupied units appear here so you can manage rent and record payments.');
        return;
      }

      list.innerHTML =
        '<div class="table-wrap"><table><thead><tr><th>Unit</th><th>Tenants</th><th class="num">Rent</th><th>Due Day</th><th>Next Due</th><th class="num">Balance</th><th>Status</th><th></th></tr></thead><tbody>' +
        rows.map(function (u) {
          return '<tr data-id="' + esc(u.id) + '">' +
            '<td><button type="button" class="link-btn" data-action="view">' + esc(unitLabel(u)) + '</button></td>' +
            '<td>' + tenantNames(u) + '</td>' +
            '<td class="num">' + money(u.rent) + '</td>' +
            '<td>' + esc(ordinal(u.dueDay)) + '</td>' +
            '<td>' + fmtDate(u.dueDate) + '</td>' +
            '<td class="num">' + money(u.balance) + '</td>' +
            '<td>' + badge(u.paymentStatus) + '</td>' +
            '<td class="actions">' +
            (u.paymentStatus === 'Paid'
              ? '<button type="button" class="btn btn-sm btn-soft" disabled>Paid</button>'
              : '<button type="button" class="btn btn-sm btn-primary" data-action="pay">Mark as Paid</button>') +
            ' <button type="button" class="btn btn-sm btn-ghost" data-action="rent">Edit Rent</button></td></tr>';
        }).join('') +
        '</tbody></table></div>';
    }

    list.addEventListener('click', function (e) {
      const btn = e.target.closest('button[data-action]');
      if (!btn || btn.disabled) return;
      const id = btn.closest('tr').dataset.id;
      if (btn.dataset.action === 'view') openUnitDetails(id, render);
      if (btn.dataset.action === 'pay') markPaidFlow(id, render);
      if (btn.dataset.action === 'rent') openRentForm(id, render);
    });

    document.getElementById('payment-search').addEventListener('input', function (e) {
      state.search = e.target.value;
      render();
    });

    document.getElementById('payment-filter').addEventListener('change', function (e) {
      state.filter = e.target.value;
      render();
    });

    render();
  }

  function initHistory() {
    const list = document.getElementById('history-list');
    const search = document.getElementById('history-search');
    const month = document.getElementById('history-month');

    async function render() {
      const all = await Api.getPayments();
      const term = search.value.trim().toLowerCase();
      const rows = all.filter(function (p) {
        const matchText = !term ||
          String(p.unitNumber).toLowerCase().indexOf(term) !== -1 ||
          String(p.tenants || '').toLowerCase().indexOf(term) !== -1;
        const matchMonth = !month.value || String(p.paidOn || '').slice(0, 7) === month.value;
        return matchText && matchMonth;
      });

      if (!rows.length) {
        list.innerHTML = all.length
          ? emptyState('No matching payments', 'Try a different search or month.')
          : emptyState('No payments yet', 'Payments appear here once a unit is marked as paid.');
        return;
      }

      const total = rows.reduce(function (sum, p) { return sum + Number(p.amount); }, 0);
      list.innerHTML =
        '<div class="table-wrap"><table><thead><tr><th>Date Paid</th><th>Unit</th><th>Tenants</th><th>Covered Due Date</th><th class="num">Amount</th></tr></thead><tbody>' +
        rows.map(function (p) {
          return '<tr><td>' + fmtDate(p.paidOn) + '</td><td>Unit ' + esc(p.unitNumber) + '</td><td>' +
            (p.tenants ? esc(p.tenants) : '<span class="muted">No tenant</span>') + '</td><td>' +
            fmtDate(p.dueDate) + '</td><td class="num">' + money(p.amount) + '</td></tr>';
        }).join('') +
        '</tbody><tfoot><tr><td colspan="4">Total (' + rows.length + ' payment' + (rows.length > 1 ? 's' : '') + ')</td><td class="num">' +
        money(total) + '</td></tr></tfoot></table></div>';
    }

    search.addEventListener('input', render);
    month.addEventListener('change', render);
    document.getElementById('history-clear').addEventListener('click', function () {
      search.value = '';
      month.value = '';
      render();
    });

    render();
  }

  function initProfile() {
    const root = document.getElementById('profile-root');
    const profile = Api.readProfileFromUrl(window.location.search);
    if (!profile) {
      root.innerHTML = '<div class="card">' + emptyState('Link not valid', 'This tenant profile link is incomplete or invalid. Please ask your landlord for a new link.') + '</div>';
      return;
    }

    const u = profile.unit;
    const tenants = Array.isArray(profile.tenants) ? profile.tenants : [];
    const payments = Array.isArray(profile.payments) ? profile.payments : [];

    root.innerHTML =
      '<section class="profile-hero"><div><h1>Unit ' + esc(u.number) + '</h1><p class="muted">Rent and payment information</p></div>' +
      badge(u.paymentStatus) + '</section>' +
      '<section class="card"><h2 class="section-title">Rent Information</h2><div class="detail-grid" style="margin-top:14px">' +
      '<div><span class="label">Rent Amount</span><strong>' + money(u.rent) + '</strong></div>' +
      '<div><span class="label">Rent Schedule</span><strong>Every ' + esc(ordinal(Number(u.dueDay))) + ' of the month</strong></div>' +
      '<div><span class="label">Next Due Date</span><strong>' + fmtDate(u.dueDate) + '</strong></div>' +
      '<div><span class="label">Outstanding Balance</span><strong>' + money(u.balance) + '</strong></div></div></section>' +
      '<section class="card"><h2 class="section-title">Tenant Information</h2><div style="margin-top:14px">' +
      (tenants.length
        ? '<ul class="plain-list">' + tenants.map(function (t) {
            return '<li><strong>' + esc(t.name) + '</strong><span>' + esc(t.mobile) + ' &middot; ' + esc(t.email) + '</span></li>';
          }).join('') + '</ul>'
        : '<p class="muted">No tenant information available.</p>') +
      '</div></section>' +
      '<section class="card"><h2 class="section-title">Unit Details</h2><div class="detail-grid" style="margin-top:14px">' +
      '<div><span class="label">Floors</span><strong>' + value(u.floors) + '</strong></div>' +
      '<div><span class="label">Bedrooms</span><strong>' + value(u.bedrooms) + '</strong></div>' +
      '<div><span class="label">Bathrooms</span><strong>' + value(u.bathrooms) + '</strong></div></div>' +
      (u.notes ? '<p>' + esc(u.notes) + '</p>' : '') + '</section>' +
      '<section class="card"><h2 class="section-title">Payment History</h2><div style="margin-top:14px">' +
      (payments.length ? paymentsTable(payments) : '<p class="muted">No payments recorded yet.</p>') +
      '</div></section>' +
      '<p class="notice">This page is read-only and shows information as of ' +
      fmtDate(profile.generatedOn) +
      '. For updates or questions, please contact your landlord.</p>';
  }

  async function initShare() {
    const root = document.getElementById('share-root');
    const token = new URLSearchParams(window.location.search).get('u');

    let data = null;
    try {
      data = token ? await Api.getPublicUnit(token) : null;
    } catch (error) {
      data = null;
    }

    if (!data || !data.unit) {
      root.innerHTML = '<div class="card">' + emptyState('Link not valid', 'This unit link is invalid or no longer available.') + '</div>';
      return;
    }

    const u = data.unit;
    const urls = data.photos.map(function (t) { return Api.photoUrl(t); });
    const available = u.status === 'Vacant';
    const yesNo = function (v) { return v ? 'Yes' : 'No'; };

    root.innerHTML =
      '<section class="profile-hero"><div><h1>Unit ' + esc(u.number) + '</h1><p class="muted">Apartment unit details</p></div>' +
      '<span class="badge ' + (available ? 'badge-paid' : 'badge-occupied') + '">' + (available ? 'Available' : 'Not available') + '</span></section>' +
      '<section class="card"><h2 class="section-title">Photos</h2><div style="margin-top:14px">' +
      (urls.length
        ? '<div class="photo-grid">' + urls.map(function (src, i) {
            return '<button type="button" class="photo-thumb" data-photo="' + i + '" aria-label="View photo ' + (i + 1) + '">' +
              '<img src="' + esc(src) + '" alt="Photo ' + (i + 1) + ' of Unit ' + esc(u.number) + '" loading="lazy"></button>';
          }).join('') + '</div><p class="muted" style="margin-top:10px">Tap a photo to zoom in.</p>'
        : '<p class="muted">No photos available.</p>') +
      '</div></section>' +
      '<section class="card"><h2 class="section-title">Unit Details</h2><div class="detail-grid" style="margin-top:14px">' +
      '<div><span class="label">Monthly Rent</span><strong>' + money(u.rent) + '</strong></div>' +
      '<div><span class="label">Floors</span><strong>' + value(u.floors) + '</strong></div>' +
      '<div><span class="label">Bedrooms</span><strong>' + value(u.bedrooms) + '</strong></div>' +
      '<div><span class="label">Bathrooms</span><strong>' + value(u.bathrooms) + '</strong></div>' +
      '<div><span class="label">Sink</span><strong>' + yesNo(u.hasSink) + '</strong></div>' +
      '<div><span class="label">Laundry Area</span><strong>' + yesNo(u.hasLaundryArea) + '</strong></div></div>' +
      (u.notes ? '<p>' + esc(u.notes) + '</p>' : '') + '</section>' +
      '<p class="notice">For inquiries, please contact the landlord.</p>';

    root.querySelectorAll('[data-photo]').forEach(function (btn) {
      btn.addEventListener('click', function () {
        openLightbox(urls, Number(btn.dataset.photo));
      });
    });
  }

  document.addEventListener('DOMContentLoaded', async function () {
    if (page === 'profile') {
      initProfile();
      return;
    }

    if (page === 'share') {
      initShare();
      return;
    }

    let authed = false;
    try {
      authed = await Api.checkAuth();
    } catch (error) {
      authed = false;
    }

    if (!authed) {
      renderGate();
      return;
    }

    renderNav();

    const handlers = {
      dashboard: initDashboard,
      units: initUnits,
      tenants: initTenants,
      payments: initPayments,
      history: initHistory,
      share: initShare
    };

    if (handlers[page]) handlers[page]();
  });
})();
