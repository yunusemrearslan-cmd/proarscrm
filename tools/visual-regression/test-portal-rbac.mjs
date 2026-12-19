#!/usr/bin/env node
/**
 * Müşteri Portalı RBAC HTTP testleri
 *
 * portalRequireAccess() çağıran portal sayfalarını (tickets.php, ticket_new.php,
 * ticket_detail.php, profile.php, 2fa_setup.php) admin, editor ve viewer portal
 * kullanıcılarıyla gerçek portal oturumu açarak test eder. POST, PUT ve DELETE
 * istekleri CSRF jetonu ile gönderilir; yetkisiz rollerin 403 aldığı ve
 * PUT/DELETE isteklerinin kayıt değiştirmediği doğrulanır.
 *
 * Kullanım:
 *   PORTAL_BASE_URL=http://127.0.0.1:8095/portal/ \
 *   PORTAL_ADMIN_EMAIL=... PORTAL_ADMIN_PASS=... \
 *   PORTAL_EDITOR_EMAIL=... PORTAL_EDITOR_PASS=... \
 *   PORTAL_VIEWER_EMAIL=... PORTAL_VIEWER_PASS=... \
 *   node tools/visual-regression/test-portal-rbac.mjs
 *
 * Varsayılan olarak admin@test.com / editor@testeditor.com / viewer@testviewer.com
 * hesapları (parola = e-posta) kullanılır. Test hesaplarının varsayılan rol
 * matrisinde en az bir portal ticket'ı olmalıdır ve 2FA kapalı olmalıdır.
 * Testler veri oluşturur; yalnızca test/QA veritabanına karşı çalıştırın.
 */

import http from 'node:http';
import https from 'node:https';

const BASE_URL = (process.env.PORTAL_BASE_URL || 'http://localhost:8080/portal/').replace(/\/?$/, '/');

const ACCOUNTS = [
  {
    name: 'admin',
    email: process.env.PORTAL_ADMIN_EMAIL || 'admin@test.com',
    password: process.env.PORTAL_ADMIN_PASS || 'admin@test.com',
    canCreate: true,
    canUpdate: true,
  },
  {
    name: 'editor',
    email: process.env.PORTAL_EDITOR_EMAIL || 'editor@testeditor.com',
    password: process.env.PORTAL_EDITOR_PASS || 'editor@testeditor.com',
    canCreate: true,
    canUpdate: true,
  },
  {
    name: 'viewer',
    email: process.env.PORTAL_VIEWER_EMAIL || 'viewer@testviewer.com',
    password: process.env.PORTAL_VIEWER_PASS || 'viewer@testviewer.com',
    canCreate: false,
    canUpdate: false,
  },
];

let passed = 0;
let failed = 0;
const failures = [];

function check(name, condition, detail = '') {
  if (condition) {
    passed++;
    console.log(`  [PASS] ${name}`);
  } else {
    failed++;
    const label = name + (detail ? ` — ${detail}` : '');
    failures.push(label);
    console.log(`  [FAIL] ${name}${detail ? ` — ${detail}` : ''}`);
  }
}

function decodeHtml(value) {
  return String(value)
    .replace(/&amp;/g, '&')
    .replace(/&quot;/g, '"')
    .replace(/&#0*39;|&#x0*27;/gi, "'")
    .replace(/&lt;/g, '<')
    .replace(/&gt;/g, '>');
}

function inputValue(html, name) {
  const escaped = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  let match = html.match(new RegExp(`<input\\b[^>]*\\bname=["']${escaped}["'][^>]*>`, 'i'));
  if (!match) {
    return '';
  }
  const valueMatch = match[0].match(/\bvalue=["']([^"']*)["']/i);
  return valueMatch ? decodeHtml(valueMatch[1]) : '';
}

function controlTag(html, name) {
  const escaped = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const match = html.match(new RegExp(`<(?:select|input)\\b[^>]*\\bname=["']${escaped}["'][^>]*>`, 'i'));
  return match ? match[0] : '';
}

function getProfileFormIndex(html, name) {
  const escaped = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const controlRe = new RegExp(`\\bname=["']${escaped}["']`, 'i');
  const formRe = /<form\b([^>]*)>([\s\S]*?)<\/form>/gi;
  let index = 0;
  let match;
  while ((match = formRe.exec(html)) !== null) {
    const attrs = match[1];
    const inner = match[2];
    const isGetProfile = /\bmethod\s*=\s*["']GET["']/i.test(attrs)
      && /\baction\s*=\s*["'](?:[^"']*\/)?profile\.php(?:\?[^"']*)?["']/i.test(attrs);
    if (isGetProfile && controlRe.test(inner)) {
      return index;
    }
    index++;
  }
  return -1;
}

function selectHasSelectedOption(html, name, value) {
  const escapedName = name.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const escapedValue = value.replace(/[.*+?^${}()|[\]\\]/g, '\\$&');
  const selectMatch = html.match(new RegExp(`<select\\b[^>]*\\bname=["']${escapedName}["'][^>]*>([\\s\\S]*?)<\\/select>`, 'i'));
  if (!selectMatch) {
    return false;
  }
  const optionMatch = selectMatch[1].match(new RegExp(`<option\\b[^>]*\\bvalue=["']${escapedValue}["'][^>]*>`, 'i'));
  return !!optionMatch && /\bselected\b/i.test(optionMatch[0]);
}

function extractTicketId(html) {
  const match = html.match(/ticket_detail\.php\?id=(\d+)/);
  return match ? Number(match[1]) : null;
}

class PortalSession {
  constructor(baseUrl) {
    this.baseUrl = baseUrl;
    this.cookies = new Map();
  }

  cookieHeader() {
    return [...this.cookies.entries()].map(([key, value]) => `${key}=${value}`).join('; ');
  }

  storeCookies(setCookie) {
    const list = Array.isArray(setCookie) ? setCookie : (setCookie ? [setCookie] : []);
    for (const raw of list) {
      const first = String(raw).split(';')[0];
      const index = first.indexOf('=');
      if (index > 0) {
        this.cookies.set(first.slice(0, index).trim(), first.slice(index + 1).trim());
      }
    }
  }

  request(method, path, fields = null) {
    return new Promise((resolve, reject) => {
      const url = new URL(path, this.baseUrl);
      const body = fields ? new URLSearchParams(fields).toString() : '';
      const headers = {};
      if (this.cookies.size > 0) {
        headers.Cookie = this.cookieHeader();
      }
      if (body !== '') {
        headers['Content-Type'] = 'application/x-www-form-urlencoded';
        headers['Content-Length'] = Buffer.byteLength(body);
      }
      const transport = url.protocol === 'https:' ? https : http;
      const req = transport.request(url, { method, headers }, (res) => {
        const chunks = [];
        res.on('data', (chunk) => chunks.push(chunk));
        res.on('end', () => {
          this.storeCookies(res.headers['set-cookie']);
          resolve({
            status: res.statusCode || 0,
            headers: res.headers,
            location: res.headers.location || '',
            body: Buffer.concat(chunks).toString('utf8'),
          });
        });
      });
      req.on('error', reject);
      if (body !== '') {
        req.write(body);
      }
      req.end();
    });
  }

  csrfFrom(html) {
    const tags = html.match(/<input\b[^>]*>/gi) || [];
    for (const tag of tags) {
      if (/\bname=["']csrf_token["']/i.test(tag)) {
        const value = tag.match(/\bvalue=["']([^"']*)["']/i);
        if (value) {
          return decodeHtml(value[1]);
        }
      }
    }
    return '';
  }

  async login(email, password) {
    const post = await this.request('POST', 'index.php', { email, password });
    const locPath = post.location ? new URL(post.location, this.baseUrl).pathname : '';
    if (post.status !== 302 || !locPath.endsWith('/dashboard.php')) {
      return { status: post.status, body: post.body, location: post.location };
    }
    return this.request('GET', post.location || 'dashboard.php');
  }
}

function newSession() {
  return new PortalSession(BASE_URL);
}

async function freshToken(session, path) {
  const res = await session.request('GET', path);
  return { res, token: session.csrfFrom(res.body) };
}

function isForbidden(res) {
  return res.status === 403 && res.body.includes('Yetkisiz Erişim');
}

function isRedirectTo(res, pathPart) {
  if (res.status !== 302 || !res.location) {
    return false;
  }
  const target = new URL(res.location, BASE_URL);
  return (target.pathname + target.search).includes(pathPart);
}

async function run() {
  console.log(`=== Portal RBAC HTTP Testleri (${BASE_URL}) ===\n`);

  // Oturumsuz erişim: portalRequireAccess() giriş sayfasına yönlendirmeli
  const anon = newSession();
  for (const method of ['GET', 'POST', 'PUT', 'DELETE']) {
    const res = await anon.request(method, 'tickets.php', method === 'GET' ? null : { csrf_token: 'x' });
    check(`oturumsuz ${method} tickets.php -> 302 index.php`, isRedirectTo(res, '/index.php'), `status=${res.status} loc=${res.location}`);
  }

  const sessions = {};
  for (const account of ACCOUNTS) {
    const session = newSession();
    const res = await session.login(account.email, account.password);
    check(`${account.name}: portal oturumu ile giriş -> dashboard 200`, res.status === 200 && res.body.includes('Hoş geldiniz'), `status=${res.status}`);
    sessions[account.name] = session;
  }

  if (failed > 0 && Object.values(sessions).some((s) => !s.cookies.size)) {
    console.log('\nGiriş başarısız olduğu için testler durduruldu.');
    return;
  }

  for (const account of ACCOUNTS) {
    const role = account.name;
    const session = sessions[role];
    const stamp = `${role}-${Date.now()}`;
    console.log(`\n--- [${role}] GET erişimleri ---`);

    // tickets.php: tüm roller tickets.view ile 200
    const listPage = await session.request('GET', 'tickets.php');
    check(`GET tickets.php 200 + Ticketlar`, listPage.status === 200 && listPage.body.includes('Ticketlar'), `status=${listPage.status}`);

    let ownTicketId = extractTicketId(listPage.body);
    if (!ownTicketId && process.env[`PORTAL_${role.toUpperCase()}_TICKET_ID`]) {
      ownTicketId = Number(process.env[`PORTAL_${role.toUpperCase()}_TICKET_ID`]) || null;
    }
    check(`${role} hesabına ait portal ticket'ı bulundu`, ownTicketId !== null && ownTicketId > 0, 'portal tickets.php listesinde ticket yok');

    // ticket_new.php: tickets.create
    const newPage = await session.request('GET', 'ticket_new.php');
    if (account.canCreate) {
      check(`GET ticket_new.php 200 + Yeni Ticket Oluştur`, newPage.status === 200 && newPage.body.includes('Yeni Ticket Oluştur'), `status=${newPage.status}`);
    } else {
      check(`GET ticket_new.php 403 Yetkisiz Erişim`, isForbidden(newPage), `status=${newPage.status}`);
    }

    // profile.php: profile.view / profile.update
    const profilePage = await session.request('GET', 'profile.php');
    const profileEditableOk = profilePage.status === 200
      && profilePage.body.includes('Profil Bilgileri')
      && (account.canUpdate
        ? (profilePage.body.includes('Kaydet') && !profilePage.body.includes('profil bilgilerini değiştirmeye izin vermiyor'))
        : (profilePage.body.includes('profil bilgilerini değiştirmeye izin vermiyor') && !profilePage.body.includes('>Kaydet<')));
    check(`GET profile.php 200 + rolüne uygun görünüm`, profileEditableOk, `status=${profilePage.status}`);

    const orderStatusForm = getProfileFormIndex(profilePage.body, 'order_status');
    const orderSearchForm = getProfileFormIndex(profilePage.body, 'order_q');
    const orderFilterFormOk = orderStatusForm >= 0
      && orderStatusForm === orderSearchForm
      && /onchange=["'][^"']*this\.form\.submit\(\)[^"']*["']/i.test(controlTag(profilePage.body, 'order_status'));
    check(`${role}: profile.php sipariş filtresi ayrı GET formunda`, orderFilterFormOk,
      `form=${orderStatusForm}/${orderSearchForm}`);

    const ticketStatusForm = getProfileFormIndex(profilePage.body, 'ticket_status');
    const ticketFromForm = getProfileFormIndex(profilePage.body, 'ticket_date_from');
    const ticketToForm = getProfileFormIndex(profilePage.body, 'ticket_date_to');
    const ticketFormSeparate = ticketStatusForm >= 0 && ticketStatusForm !== orderStatusForm;
    const ticketFilterFormOk = ticketFormSeparate
      && ticketStatusForm === ticketFromForm
      && ticketStatusForm === ticketToForm
      && /onchange=["'][^"']*this\.form\.submit\(\)[^"']*["']/i.test(controlTag(profilePage.body, 'ticket_status'))
      && /onchange=["'][^"']*this\.form\.submit\(\)[^"']*["']/i.test(controlTag(profilePage.body, 'ticket_date_from'))
      && /onchange=["'][^"']*this\.form\.submit\(\)[^"']*["']/i.test(controlTag(profilePage.body, 'ticket_date_to'));
    check(`${role}: profile.php ticket filtresi ayrı GET formunda`, ticketFilterFormOk,
      `form=${ticketStatusForm}/${ticketFromForm}/${ticketToForm} order=${orderStatusForm}`);

    const filteredProfile = await session.request('GET', 'profile.php?order_status=pending&order_q=QA&ticket_status=open&ticket_date_from=2026-12-01&ticket_date_to=2026-12-31');
    const profileFilterStateOk = filteredProfile.status === 200
      && selectHasSelectedOption(filteredProfile.body, 'order_status', 'pending')
      && inputValue(filteredProfile.body, 'order_q') === 'QA'
      && selectHasSelectedOption(filteredProfile.body, 'ticket_status', 'open')
      && inputValue(filteredProfile.body, 'ticket_date_from') === '2026-12-01'
      && inputValue(filteredProfile.body, 'ticket_date_to') === '2026-12-31';
    check(`${role}: profile.php GET filtreleri seçili değerleri korur`, profileFilterStateOk,
      `status=${filteredProfile.status}`);

    // ticket_detail.php?id=...: tickets.view + tickets.update (not formu)
    let detailHref = `ticket_detail.php?id=${ownTicketId}`;
    const detailPage = await session.request('GET', detailHref);
    const detailOk = detailPage.status === 200
      && (account.canUpdate ? detailPage.body.includes('Not Ekle') : !detailPage.body.includes('Not Ekle'));
    check(`GET ticket_detail.php?id=${ownTicketId} 200 + not formu rolüne uygun`, detailOk, `status=${detailPage.status}`);

    // 2fa_setup.php: profile.view + profile.update
    const faPage = await session.request('GET', '2fa_setup.php');
    const faOk = faPage.status === 200 && (account.canUpdate
      ? faPage.body.includes("2FA'yı Etkinleştir")
      : (faPage.body.includes('2FA ayarlarını değiştirmeye izin vermiyor') && !faPage.body.includes("2FA'yı Etkinleştir")));
    check(`GET 2fa_setup.php 200 + rolüne uygun 2FA görünümü`, faOk, `status=${faPage.status}`);

    console.log(`\n--- [${role}] POST / PUT / DELETE + CSRF ---`);

    const { token: profileToken } = await freshToken(session, 'profile.php');
    check(`${role}: profile.php formundan CSRF jetonu alındı`, profileToken.length > 0);

    // ticket_new.php: yetkisiz rol tüm metotlarda 403; yetkili rol POST ile ticket açar
    const putTicketSubject = `QA portal PUT ticket ${stamp}`;
    const delTicketSubject = `QA portal DELETE ticket ${stamp}`;
    if (!account.canCreate) {
      const badSubject = `QA portal viewer create ${stamp}`;
      const postNew = await session.request('POST', 'ticket_new.php', {
        csrf_token: profileToken, subject: badSubject, description: 'Yetkisiz deneme',
      });
      const afterPostList = await session.request('GET', 'tickets.php');
      check('POST ticket_new.php + CSRF -> 403, ticket oluşmadı',
        isForbidden(postNew) && !afterPostList.body.includes(badSubject), `status=${postNew.status}`);

      const putNew = await session.request('PUT', 'ticket_new.php', {
        csrf_token: profileToken, subject: putTicketSubject, description: 'Yetkisiz PUT denemesi',
      });
      const afterPutList = await session.request('GET', 'tickets.php');
      check('PUT ticket_new.php + CSRF -> 403, ticket oluşmadı',
        isForbidden(putNew) && !afterPutList.body.includes(putTicketSubject), `status=${putNew.status}`);

      const delNew = await session.request('DELETE', 'ticket_new.php', {
        csrf_token: profileToken, subject: delTicketSubject, description: 'Yetkisiz DELETE denemesi',
      });
      const afterDelList = await session.request('GET', 'tickets.php');
      check('DELETE ticket_new.php + CSRF -> 403, ticket oluşmadı',
        isForbidden(delNew) && !afterDelList.body.includes(delTicketSubject), `status=${delNew.status}`);
    } else {
      const { token: newToken } = await freshToken(session, 'ticket_new.php');
      const invalidSubject = `QA portal invalid csrf ticket ${stamp}`;
      const badCsrf = await session.request('POST', 'ticket_new.php', {
        csrf_token: '0'.repeat(64), subject: invalidSubject, description: 'Geçersiz CSRF denemesi',
      });
      const afterBadList = await session.request('GET', 'tickets.php');
      check('POST ticket_new.php geçersiz CSRF -> 200 form hatası, ticket oluşmadı',
        badCsrf.status === 200
        && badCsrf.body.includes('Güvenlik doğrulaması başarısız')
        && !afterBadList.body.includes(invalidSubject),
        `status=${badCsrf.status}`);

      const createSubject = `QA portal POST ticket ${stamp}`;
      const postNew = await session.request('POST', 'ticket_new.php', {
        csrf_token: newToken, subject: createSubject, description: 'Portal RBAC HTTP test ticket',
      });
      const createdId = extractTicketId(postNew.location || '');
      const createdDetail = createdId ? await session.request('GET', `ticket_detail.php?id=${createdId}`) : { status: 0, body: '' };
      const afterCreateList = await session.request('GET', 'tickets.php');
      check('POST ticket_new.php + CSRF -> 302 ticket_detail, ticket oluştu',
        isRedirectTo(postNew, `ticket_detail.php?id=${createdId}`)
        && createdId !== null
        && createdDetail.status === 200
        && createdDetail.body.includes(createSubject)
        && afterCreateList.body.includes(createSubject),
        `status=${postNew.status} loc=${postNew.location}`);
      if (createdId) {
        ownTicketId = createdId;
        detailHref = `ticket_detail.php?id=${ownTicketId}`;
      }

      const putNew = await session.request('PUT', 'ticket_new.php', {
        csrf_token: newToken, subject: putTicketSubject, description: 'PUT ile ticket denenemez',
      });
      const afterPutList = await session.request('GET', 'tickets.php');
      check('PUT ticket_new.php + CSRF -> 200 sayfa, ticket oluşmadı',
        putNew.status === 200 && putNew.body.includes('Yeni Ticket Oluştur') && !afterPutList.body.includes(putTicketSubject),
        `status=${putNew.status}`);

      const delNew = await session.request('DELETE', 'ticket_new.php', {
        csrf_token: newToken, subject: delTicketSubject, description: 'DELETE ile ticket denenemez',
      });
      const afterDelList = await session.request('GET', 'tickets.php');
      check('DELETE ticket_new.php + CSRF -> 200 sayfa, ticket oluşmadı',
        delNew.status === 200 && delNew.body.includes('Yeni Ticket Oluştur') && !afterDelList.body.includes(delTicketSubject),
        `status=${delNew.status}`);
    }

    // profile.php: güncelleme yetkisi
    const initialFullName = inputValue(profilePage.body, 'full_name');
    const initialCompany = inputValue(profilePage.body, 'company_name');
    const initialEmail = inputValue(profilePage.body, 'email');
    const hackedName = `QA Hacked ${stamp}`;
    let expectedName = initialFullName;
    const profileForm = await freshToken(session, 'profile.php');
    const postProfile = await session.request('POST', 'profile.php', {
      csrf_token: profileForm.token, full_name: hackedName, company_name: initialCompany, email: initialEmail,
    });
    if (account.canUpdate) {
      const afterProfile = await session.request('GET', 'profile.php');
      expectedName = hackedName;
      check('POST profile.php + CSRF -> 302, profil güncellendi',
        isRedirectTo(postProfile, '/profile.php') && afterProfile.status === 200 && afterProfile.body.includes(hackedName),
        `status=${postProfile.status} loc=${postProfile.location}`);
    } else {
      const afterProfile = await session.request('GET', 'profile.php');
      check('POST profile.php + CSRF -> 403, isim değişmedi',
        isForbidden(postProfile) && !afterProfile.body.includes(hackedName) && afterProfile.body.includes(initialFullName),
        `status=${postProfile.status}`);
    }

    if (!account.canCreate) {
      const profileTicketSubject = `QA portal viewer profile ticket ${stamp}`;
      const postProfileTicket = await session.request('POST', 'profile.php', {
        csrf_token: profileToken, ticket_action: 'create', subject: profileTicketSubject, description: 'Yetkisiz deneme',
      });
      const afterList = await session.request('GET', 'tickets.php');
      check('POST profile.php ticket_action=create + CSRF -> 403, ticket oluşmadı',
        isForbidden(postProfileTicket) && !afterList.body.includes(profileTicketSubject), `status=${postProfileTicket.status}`);
    }

    const putName = `QA PUT name ${stamp}`;
    const putProfile = await session.request('PUT', 'profile.php', {
      csrf_token: profileToken, full_name: putName, company_name: initialCompany, email: initialEmail,
    });
    const afterPutProfile = await session.request('GET', 'profile.php');
    check('PUT profile.php + CSRF -> 200, isim değişmedi',
      putProfile.status === 200
      && putProfile.body.includes(expectedName)
      && !putProfile.body.includes(putName)
      && afterPutProfile.body.includes(expectedName)
      && !afterPutProfile.body.includes(putName),
      `status=${putProfile.status}`);

    const delName = `QA DELETE name ${stamp}`;
    const delProfile = await session.request('DELETE', 'profile.php', {
      csrf_token: profileToken, full_name: delName, company_name: initialCompany, email: initialEmail,
    });
    const afterDelProfile = await session.request('GET', 'profile.php');
    check('DELETE profile.php + CSRF -> 200, isim değişmedi',
      delProfile.status === 200
      && delProfile.body.includes(expectedName)
      && !delProfile.body.includes(delName)
      && afterDelProfile.body.includes(expectedName)
      && !afterDelProfile.body.includes(delName),
      `status=${delProfile.status}`);

    // tickets.php ve ticket_detail.php not ekleme işlemleri
    const detail = await freshToken(session, detailHref);
    const listToken = detail.token;

    const postListNote = await session.request('POST', 'tickets.php', {
      csrf_token: listToken, action: 'add_note', ticket_id: ownTicketId, message: `QA list note ${stamp}`,
    });
    if (account.canUpdate) {
      const follow = await session.request('GET', postListNote.location || detailHref);
      check('POST tickets.php add_note + CSRF -> 302, not eklendi',
        isRedirectTo(postListNote, `ticket_detail.php?id=${ownTicketId}`)
        && follow.status === 200
        && follow.body.includes('Not eklendi.')
        && follow.body.includes(`QA list note ${stamp}`),
        `status=${postListNote.status} loc=${postListNote.location}`);
    } else {
      const follow = await session.request('GET', detailHref);
      check('POST tickets.php add_note + CSRF -> 403, not eklenmedi',
        isForbidden(postListNote) && !follow.body.includes(`QA list note ${stamp}`),
        `status=${postListNote.status}`);
    }

    const detail2 = await freshToken(session, detailHref);
    const postDetailNote = await session.request('POST', detailHref, {
      csrf_token: detail2.token, action: 'add_note', message: `QA detail note ${stamp}`,
    });
    if (account.canUpdate) {
      const follow = await session.request('GET', postDetailNote.location || detailHref);
      check('POST ticket_detail.php add_note + CSRF -> 302, not eklendi',
        isRedirectTo(postDetailNote, `ticket_detail.php?id=${ownTicketId}`)
        && follow.status === 200
        && follow.body.includes('Not eklendi.')
        && follow.body.includes(`QA detail note ${stamp}`),
        `status=${postDetailNote.status} loc=${postDetailNote.location}`);

      const invalidMsg = `QA detail invalid csrf note ${stamp}`;
      const badDetail = await session.request('POST', detailHref, {
        csrf_token: 'f'.repeat(64), action: 'add_note', message: invalidMsg,
      });
      const followBad = await session.request('GET', badDetail.location || detailHref);
      check('POST ticket_detail.php geçersiz CSRF -> 302, not eklenmedi',
        badDetail.status === 302
        && followBad.status === 200
        && followBad.body.includes('Güvenlik doğrulaması başarısız')
        && !followBad.body.includes(invalidMsg),
        `status=${badDetail.status}`);
    } else {
      const follow = await session.request('GET', detailHref);
      check('POST ticket_detail.php add_note + CSRF -> 403, not eklenmedi',
        isForbidden(postDetailNote) && !follow.body.includes(`QA detail note ${stamp}`),
        `status=${postDetailNote.status}`);
    }

    const putNote = `QA PUT note ${stamp}`;
    const putDetail = await session.request('PUT', detailHref, {
      csrf_token: detail2.token, action: 'add_note', message: putNote,
    });
    const afterPutDetail = await session.request('GET', detailHref);
    check('PUT ticket_detail.php + CSRF -> 200, not eklenmedi',
      putDetail.status === 200 && !putDetail.body.includes(putNote) && !afterPutDetail.body.includes(putNote),
      `status=${putDetail.status}`);

    const delNote = `QA DELETE note ${stamp}`;
    const delDetail = await session.request('DELETE', detailHref, {
      csrf_token: detail2.token, action: 'add_note', message: delNote,
    });
    const afterDelDetail = await session.request('GET', detailHref);
    check('DELETE ticket_detail.php + CSRF -> 200, not eklenmedi',
      delDetail.status === 200 && !delDetail.body.includes(delNote) && !afterDelDetail.body.includes(delNote),
      `status=${delDetail.status}`);

    const putListNote = `QA PUT list note ${stamp}`;
    const putList = await session.request('PUT', 'tickets.php', {
      csrf_token: detail2.token, action: 'add_note', ticket_id: ownTicketId, message: putListNote,
    });
    const delListNote = `QA DELETE list note ${stamp}`;
    const delList = await session.request('DELETE', 'tickets.php', {
      csrf_token: detail2.token, action: 'add_note', ticket_id: ownTicketId, message: delListNote,
    });
    const afterListMethods = await session.request('GET', detailHref);
    check('PUT/DELETE tickets.php + CSRF -> 200 sayfa, not eklenmedi',
      putList.status === 200 && delList.status === 200
      && !putList.body.includes(putListNote) && !delList.body.includes(delListNote)
      && !afterListMethods.body.includes(putListNote) && !afterListMethods.body.includes(delListNote),
      `PUT=${putList.status} DELETE=${delList.status}`);

    // 2fa_setup.php: profile.update
    const faToken = await freshToken(session, 'profile.php');
    const postFa = await session.request('POST', '2fa_setup.php', {
      csrf_token: faToken.token, action: 'disable', code: '000000',
    });
    if (account.canUpdate) {
      check('POST 2fa_setup.php disable + CSRF -> 200 doğrulama hatası (403 değil)',
        postFa.status === 200 && postFa.body.includes('Doğrulama kodu hatalı.'),
        `status=${postFa.status}`);
    } else {
      check('POST 2fa_setup.php disable + CSRF -> 403',
        isForbidden(postFa), `status=${postFa.status}`);
    }

    const faToken2 = await freshToken(session, 'profile.php');
    const putFa = await session.request('PUT', '2fa_setup.php', {
      csrf_token: faToken2.token, action: 'disable', code: '000000',
    });
    const delFa = await session.request('DELETE', '2fa_setup.php', {
      csrf_token: faToken2.token, action: 'disable', code: '000000',
    });
    const faAfter = await session.request('GET', '2fa_setup.php');
    const faStillOff = account.canUpdate
      ? faAfter.body.includes("2FA'yı Etkinleştir")
      : faAfter.body.includes('2FA ayarlarını değiştirmeye izin vermiyor');
    check('PUT/DELETE 2fa_setup.php + CSRF -> 200, 2FA durumu değişmedi',
      putFa.status === 200 && delFa.status === 200 && faStillOff,
      `PUT=${putFa.status} DELETE=${delFa.status}`);
  }
}

run()
  .catch((err) => {
    failed++;
    failures.push(`runner error: ${err.message}`);
    console.error(`\n[ERROR] ${err.stack || err.message}`);
  })
  .finally(() => {
    console.log('\n=== Test Özeti ===');
    console.log(`Geçen: ${passed}`);
    console.log(`Başarısız: ${failed}`);
    console.log(`Toplam: ${passed + failed}`);
    if (failures.length > 0) {
      console.log('\nBaşarısız kontroller:');
      for (const failure of failures) {
        console.log(` - ${failure}`);
      }
      process.exit(1);
    }
    console.log('\nPortal RBAC HTTP testleri geçti.');
    process.exit(0);
  });
