(function (global) {
  const BASE = (
    (global.AppConfig && global.AppConfig.API_BASE_URL) ||
    'https://amck-2.onrender.com/api'
  ).replace(/\/$/, '');

  async function request(method, endpoint, body, query) {
    const url = BASE + '/' + endpoint + '.php' +
      (query ? '?' + new URLSearchParams(query).toString() : '');

    const options = {
      method: method,
      credentials: 'include',
      headers: { Accept: 'application/json' }
    };

    if (body !== undefined) {
      options.headers['Content-Type'] = 'application/json';
      options.body = JSON.stringify(body);
    }

    let response;

    try {
      response = await global.fetch(url, options);
    } catch (error) {
      console.error('API connection error:', error);
      throw new Error(
        'Cannot connect to the AMCK server. Please check your Render backend, API URL, and CORS settings.'
      );
    }

    let data;

    try {
      data = await response.json();
    } catch (error) {
      throw new Error(
        'The server returned an invalid response. Check the Render logs.'
      );
    }

    if (!response.ok) {
      const failure = new Error(
        data.error || data.message || 'Request failed (' + response.status + ').'
      );
      failure.status = response.status;
      throw failure;
    }

    return data || {};
  }

  function pad(n) {
    return String(n).padStart(2, '0');
  }

  function toISO(date) {
    return date.getFullYear() + '-' +
      pad(date.getMonth() + 1) + '-' +
      pad(date.getDate());
  }

  function todayISO() {
    return toISO(new Date());
  }

  function parseISO(iso) {
    const parts = String(iso).slice(0, 10).split('-').map(Number);
    return new Date(parts[0], parts[1] - 1, parts[2]);
  }

  function nextDueAfter(tenant) {
    const dueDay = Number(tenant.dueDay || 1);
    const current = tenant.dueDate
      ? parseISO(tenant.dueDate)
      : new Date();

    const target = new Date(
      current.getFullYear(),
      current.getMonth() + 1,
      1
    );

    const lastDay = new Date(
      target.getFullYear(),
      target.getMonth() + 1,
      0
    ).getDate();

    target.setDate(Math.min(dueDay, lastDay));
    return toISO(target);
  }

  async function requestOtp(email) {
    return request(
      'POST',
      'auth',
      { email: email },
      { action: 'request-otp' }
    );
  }

  async function verifyOtp(email, pin) {
    return request(
      'POST',
      'auth',
      { email: email, pin: pin },
      { action: 'verify-otp' }
    );
  }

  async function logout() {
    await request('POST', 'auth', {}, { action: 'logout' });
  }

  async function checkAuth() {
    const data = await request(
      'GET',
      'auth',
      undefined,
      { action: 'status' }
    );
    return Boolean(data.authenticated);
  }

  async function getUnits() {
    return (await request('GET', 'units')).units;
  }

  async function getUnit(id) {
    try {
      return (await request(
        'GET',
        'units',
        undefined,
        { id: id }
      )).unit;
    } catch (error) {
      if (error.status === 404) return null;
      throw error;
    }
  }

  async function addUnit(data) {
    return (await request('POST', 'units', data)).unit;
  }

  async function updateUnit(id, data) {
    return request(
      'PUT',
      'units',
      Object.assign({}, data, {
        id: id,
        action: 'details'
      })
    );
  }

  async function setOccupancy(id, occupancy) {
    return request('PUT', 'units', {
      id: id,
      action: 'occupancy',
      occupancy: occupancy
    });
  }

  async function updateRent(id, data) {
    return request(
      'PUT',
      'units',
      Object.assign({}, data, {
        id: id,
        action: 'rent'
      })
    );
  }

  async function deleteUnits(ids) {
    return request('DELETE', 'units', { ids: ids });
  }

  // Get all tenants. Supports both array and object API responses.
  async function getTenants() {
    const response = await request('GET', 'tenants');

    console.log('TENANTS API RESPONSE:', response);

    if (Array.isArray(response)) {
      return response;
    }

    if (response && Array.isArray(response.tenants)) {
      return response.tenants;
    }

    return [];
  }

  async function getTenant(id) {
    try {
      const response = await request(
        'GET',
        'tenants',
        undefined,
        { id: id }
      );

      return response.tenant;
    } catch (error) {
      if (error.status === 404) return null;
      throw error;
    }
  }

  async function addTenant(data) {
    return (await request('POST', 'tenants', data)).tenant;
  }

  async function updateTenant(id, data) {
    return (await request(
      'PUT',
      'tenants',
      Object.assign({}, data, { id: id })
    )).tenant;
  }

  async function deleteTenant(id) {
    return request('DELETE', 'tenants', { id: id });
  }

  /* Mark a unit's rent as paid for this month */
  async function markPaid(unitId) {
    if (!unitId) {
      throw new Error('A valid unit ID is required.');
    }

    const paymentResult = await request(
      'POST',
      'payments',
      { unitId: unitId }
    );

    // Preserve the existing tenant profile link workflow.
    try {
      paymentResult.profileLink = await generateProfileLink(unitId);
    } catch (error) {
      console.error('Profile link generation error:', error);
      paymentResult.profileLink = null;
    }

    return paymentResult;
  }

  async function getPayments(unitId) {
    return (await request(
      'GET',
      'payments',
      undefined,
      unitId ? { unitId: unitId } : undefined
    )).payments;
  }

  async function getStats() {
    return (await request('GET', 'dashboard')).stats;
  }

  async function buildProfile(unitId) {
    const results = await Promise.all([
      getUnit(unitId),
      getPayments(unitId)
    ]);

    const unit = results[0];

    if (!unit) throw new Error('Unit not found.');

    return {
      generatedOn: todayISO(),
      unit: {
        number: unit.number,
        floors: unit.floors,
        bedrooms: unit.bedrooms,
        bathrooms: unit.bathrooms,
        notes: unit.notes,
        rent: unit.rent,
        dueDay: unit.dueDay,
        dueDate: unit.dueDate,
        paymentStatus: unit.paymentStatus,
        balance: unit.balance
      },
      tenants: (unit.tenants || []).map(function (t) {
        return {
          name: t.name,
          mobile: t.mobile,
          email: t.email
        };
      }),
      payments: results[1].map(function (p) {
        return {
          paidOn: p.paidOn,
          dueDate: p.dueDate,
          amount: p.amount
        };
      })
    };
  }

  function encodeProfile(profile) {
    const bytes = new TextEncoder().encode(JSON.stringify(profile));
    let binary = '';

    bytes.forEach(function (b) {
      binary += String.fromCharCode(b);
    });

    return global.btoa(binary)
      .replace(/\+/g, '-')
      .replace(/\//g, '_')
      .replace(/=+$/, '');
  }

  function decodeProfile(text) {
    const base64 = text.replace(/-/g, '+').replace(/_/g, '/');
    const binary = global.atob(
      base64 + '==='.slice((base64.length + 3) % 4)
    );

    const bytes = Uint8Array.from(binary, function (c) {
      return c.charCodeAt(0);
    });

    return JSON.parse(new TextDecoder().decode(bytes));
  }

  async function generateProfileLink(unitId) {
    const profile = await buildProfile(unitId);
    const url = new URL('tenant-profile.html', global.location.href);

    url.searchParams.set('d', encodeProfile(profile));
    return url.href;
  }

  function readProfileFromUrl(search) {
    const data = new URLSearchParams(search).get('d');

    if (!data) return null;

    try {
      const profile = decodeProfile(data);
      return profile && profile.unit ? profile : null;
    } catch (error) {
      return null;
    }
  }

  function photoUrl(token) {
    return BASE + '/photo.php?t=' + encodeURIComponent(token);
  }

  function prepareImage(file) {
    return new Promise(function (resolve, reject) {
      if (!file || !/^image\//.test(file.type)) {
        reject(new Error('Please choose an image file.'));
        return;
      }

      const url = URL.createObjectURL(file);
      const img = new Image();

      img.onload = function () {
        const scale = Math.min(1, 1280 / Math.max(img.width, img.height));
        const canvas = document.createElement('canvas');

        canvas.width = Math.round(img.width * scale);
        canvas.height = Math.round(img.height * scale);

        const ctx = canvas.getContext('2d');
        ctx.fillStyle = '#fff';
        ctx.fillRect(0, 0, canvas.width, canvas.height);
        ctx.drawImage(img, 0, 0, canvas.width, canvas.height);

        URL.revokeObjectURL(url);
        resolve(canvas.toDataURL('image/jpeg', 0.82));
      };

      img.onerror = function () {
        URL.revokeObjectURL(url);
        reject(new Error('Could not read that image. Try a JPG or PNG.'));
      };

      img.src = url;
    });
  }

  async function getUnitPhotos(unitId) {
    return (await request(
      'GET',
      'unit-photos',
      undefined,
      { unitId: unitId }
    )).photos;
  }

  async function uploadUnitPhoto(unitId, image) {
    return (await request(
      'POST',
      'unit-photos',
      { unitId: unitId, image: image }
    )).photo;
  }

  async function deleteUnitPhotos(ids) {
    return request('DELETE', 'unit-photos', { ids: ids });
  }

  async function getTenantHistory(unitId) {
    return (await request(
      'GET',
      'tenant-history',
      undefined,
      { unitId: unitId }
    )).history;
  }

  async function createShareLink(unitId) {
    const data = await request('POST', 'share', { unitId: unitId });
    const url = new URL('unit-details.html', global.location.href);

    url.searchParams.set('u', data.token);
    return url.href;
  }

  async function getPublicUnit(token) {
    return request('GET', 'public-unit', undefined, { token: token });
  }

  global.Api = {
    parseISO,
    todayISO,
    nextDueAfter,
    requestOtp,
    verifyOtp,
    logout,
    checkAuth,
    getUnits,
    getUnit,
    addUnit,
    updateUnit,
    setOccupancy,
    updateRent,
    deleteUnits,
    getTenants,
    getTenant,
    addTenant,
    updateTenant,
    deleteTenant,
    markPaid,
    getPayments,
    getStats,
    generateProfileLink,
    readProfileFromUrl,
    photoUrl,
    prepareImage,
    getUnitPhotos,
    uploadUnitPhoto,
    deleteUnitPhotos,
    getTenantHistory,
    createShareLink,
    getPublicUnit
  };
})(globalThis);
