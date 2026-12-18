// 診所掛號系統前端
// 流程：選身分 → 選分頁 → 呼叫 /api/*.php → 把拿到的資料畫成 HTML

// ---------- 1. 目前狀態 ----------
const state = {
  role: localStorage.role || 'patient',
  pid: Number(localStorage.pid) || null, // 目前的病人編號
  did: Number(localStorage.did) || null, // 目前的醫師編號
  tab: null,
  weekStart: today(), // 門診表從哪一天開始
  visitPid: null,     // 醫師按「看診」時帶過去的病人
};

// ---------- 2. 小工具 ----------
const $ = (selector, root = document) => root.querySelector(selector);

// 把 < > & 等符號轉掉，避免有人把名字取成 <script> 來攻擊網頁
const esc = (value) => String(value ?? '').replace(/[&<>"']/g, (c) => `&#${c.charCodeAt(0)};`);

function toDateText(d) {
  const two = (n) => String(n).padStart(2, '0');
  return `${d.getFullYear()}-${two(d.getMonth() + 1)}-${two(d.getDate())}`;
}
function today() { return toDateText(new Date()); }
function addDays(text, n) {
  const d = new Date(text + 'T00:00:00');
  d.setDate(d.getDate() + n);
  return toDateText(d);
}
const weekday = (text) => '日一二三四五六'[new Date(text + 'T00:00:00').getDay()];
const dateLabel = (text) => `${text}（${weekday(text)}）`;

const SHIFTS = ['上午', '下午', '晚上'];
const shiftOrder = (s) => (SHIFTS.indexOf(s) + 1) || 99;
const bySchedule = (a, b) => a.work_date.localeCompare(b.work_date) || shiftOrder(a.shift) - shiftOrder(b.shift);

let toastTimer;
function toast(message, bad = false) {
  const el = $('#toast');
  el.textContent = message;
  el.className = bad ? 'show bad' : 'show';
  clearTimeout(toastTimer);
  toastTimer = setTimeout(() => { el.className = ''; }, 3500);
}

// 所有 API 都從這裡出去。X-Role 告訴後端「我是誰」
async function api(method, name, data = null) {
  let url = `api/${name}.php`;
  const options = { method, headers: { 'X-Role': state.role } };
  if (method === 'GET') {
    if (data) url += '?' + new URLSearchParams(data);
  } else {
    options.headers['Content-Type'] = 'application/json';
    options.body = JSON.stringify(data);
  }
  const res = await fetch(url, options).catch(() => { throw new Error('連不上伺服器'); });
  const json = await res.json().catch(() => { throw new Error('伺服器回應格式錯誤'); });
  if (!json.ok) throw new Error(json.error);
  return json.data;
}

// 產生表格。rows 是已經組好的 <tr> 字串
function table(heads, rows, emptyText) {
  if (!rows.length) return `<p class="empty">${emptyText}</p>`;
  const th = heads.map((h) => (h.startsWith('#') ? `<th class="num">${h.slice(1)}</th>` : `<th>${h}</th>`)).join('');
  return `<div class="scroll"><table><thead><tr>${th}</tr></thead><tbody>${rows.join('')}</tbody></table></div>`;
}

function options(list, idKey, nameKey, selected) {
  return list.map((x) => `<option value="${x[idKey]}" ${x[idKey] === selected ? 'selected' : ''}>${esc(x[nameKey])}</option>`).join('');
}

// ---------- 3. 病人 ----------
async function viewBooking() {
  const days = Array.from({ length: 7 }, (_, i) => addDays(state.weekStart, i));
  const [schedules, mine] = await Promise.all([
    api('GET', 'schedules'),
    api('GET', 'appointments', { pid: state.pid }),
  ]);
  const booked = new Set(mine.map((a) => a.schedule_id));
  const shifts = [...new Set([...SHIFTS, ...schedules.map((s) => s.shift)])];

  const slot = (s) => {
    const isMine = booked.has(s.schedule_id);
    const full = Number(s.remaining_quota) <= 0;
    const note = isMine ? '已掛號' : full ? '額滿' : `剩 ${s.remaining_quota} 位`;
    return `<button class="slot ${isMine ? 'mine' : ''}" data-act="book" data-id="${s.schedule_id}"
      data-text="${esc(`${dateLabel(s.work_date)}${s.shift} ${s.doctor_name}`)}" ${isMine || full ? 'disabled' : ''}>
      <b>${esc(s.doctor_name)}</b><span>${note}</span></button>`;
  };
  const head = days.map((d) => `<th>${d.slice(5).replace('-', '/')}<small>星期${weekday(d)}</small></th>`).join('');
  const body = shifts.map((shift) => `<tr><th>${esc(shift)}</th>${days.map((d) =>
    `<td>${schedules.filter((s) => s.work_date === d && s.shift === shift).map(slot).join('')}</td>`).join('')}</tr>`).join('');
  const hasAny = schedules.some((s) => days.includes(s.work_date));

  return `<h2>門診時刻表</h2>
    <p class="hint">點選醫師就能掛號。</p>
    <div class="week">
      <button class="btn line" data-act="week" data-n="-7" ${state.weekStart <= today() ? 'disabled' : ''}>前 7 天</button>
      <strong>${days[0]} 到 ${days[6]}</strong>
      <button class="btn line" data-act="week" data-n="7">後 7 天</button>
    </div>
    ${hasAny ? '' : '<p class="hint">這 7 天沒有門診，可以看後 7 天，或請管理員新增班表。</p>'}
    <div class="scroll"><table class="clinic"><thead><tr><th style="width:76px">時段</th>${head}</tr></thead><tbody>${body}</tbody></table></div>`;
}

async function viewMyAppointments() {
  const list = (await api('GET', 'appointments', { pid: state.pid })).sort(bySchedule);
  return `<h2>我的預約</h2><p class="hint">看診日期還沒過的預約可以取消。</p>` + table(
    ['日期', '時段', '醫師', ''],
    list.map((a) => `<tr><td>${dateLabel(a.work_date)}</td><td>${esc(a.shift)}</td><td>${esc(a.doctor_name)}</td>
      <td class="act">${a.work_date >= today() ? cancelButton(a) : '已過期'}</td></tr>`),
    '目前沒有預約，到「掛號」選一個時段吧。');
}
const cancelButton = (a) => `<button class="btn danger" data-act="cancel" data-pid="${a.pid}" data-id="${a.schedule_id}">取消預約</button>`;

async function viewMyRecords() {
  return '<h2>我的病歷</h2><p class="hint">每次看診的處方與費用。</p>' +
    recordCards(await api('GET', 'records', { pid: state.pid }), 'doctor_name');
}

function recordCards(records, nameKey) {
  if (!records.length) return '<p class="empty">還沒有病歷。</p>';
  return records.map((r) => `<article class="panel record">
    <header><h3>${esc(r[nameKey])}</h3><span class="hint" style="margin:0">病歷編號 ${r.rid}</span></header>
    ${table(['藥品', '#單價', '#數量', '用法'], r.prescriptions.map((p) => `<tr><td>${esc(p.medicine_name)}</td>
      <td class="num">${p.snapshot_price}</td><td class="num">${p.quantity}</td><td>${esc(p.dosage)}</td></tr>`), '沒有處方。')}
    <p class="sum">掛號費 ${r.reg_fee} ＋ 自費藥費 ${r.copay_fee} ＝ <b>${r.total_amount} 元</b></p>
  </article>`).join('');
}

// ---------- 4. 醫師 ----------
async function viewClinic() {
  const [schedules, appointments] = await Promise.all([
    api('GET', 'schedules', { did: state.did }),
    api('GET', 'appointments', { did: state.did }),
  ]);
  const coming = schedules.filter((s) => s.work_date >= today()).sort(bySchedule);
  const html = coming.map((s) => {
    const people = appointments.filter((a) => a.schedule_id === s.schedule_id);
    return `<section class="panel"><h3>${dateLabel(s.work_date)} ${esc(s.shift)}：已掛號 ${s.booked_count} / ${s.max_quota}</h3>
      ${table(['病人編號', '姓名', ''], people.map((a) => `<tr><td>${a.pid}</td><td>${esc(a.patient_name)}</td>
        <td class="act"><button class="btn line" data-act="visit" data-pid="${a.pid}">看診</button></td></tr>`), '還沒有人掛號。')}</section>`;
  }).join('');
  return `<h2>我的門診</h2><p class="hint">按「看診」會帶著病人進到寫病歷。</p>${html || '<p class="empty">今天之後沒有排班。</p>'}`;
}

let medicines = []; // 寫病歷時可以選的藥
async function viewWriteRecord() {
  const [patients, meds] = await Promise.all([api('GET', 'patients'), api('GET', 'medicines', { active_only: 1 })]);
  medicines = meds;
  return `<h2>寫病歷</h2><p class="hint">健保藥品免費，自費藥品依單價 × 數量收費。</p>
    <form class="panel" data-form="record">
      <div class="fields">
        <label>病人<select name="pid" required><option value="">請選擇</option>${
          patients.map((p) => `<option value="${p.pid}" ${p.pid === state.visitPid ? 'selected' : ''}>${p.pid}　${esc(p.patient_name)}</option>`).join('')}</select></label>
        <label>掛號費<input name="reg_fee" type="number" min="0" value="150" required></label>
      </div>
      <h3 style="margin-top:20px">處方</h3>
      <div id="meds">${medRow()}</div>
      <button type="button" class="btn line" data-act="add-med">加一種藥</button>
      <div class="foot"><span id="estimate"></span><button class="btn">存成病歷</button></div>
    </form>`;
}
const medRow = () => `<div class="med">
  <select name="mid" aria-label="藥品" required><option value="">選擇藥品</option>${medicines.map((m) =>
    `<option value="${m.mid}">${esc(m.medicine_name)}（${m.is_nhi ? '健保' : `自費 ${m.unit_price} 元`}）</option>`).join('')}</select>
  <input name="quantity" type="number" min="1" value="1" aria-label="數量" required>
  <input name="dosage" placeholder="用法，例如：一日三次 飯後" aria-label="用法" maxlength="100" required>
  <button type="button" class="btn danger" data-act="del-med">移除</button></div>`;

// 畫面上先算給醫師看；真正存進資料庫的金額由後端重新計算
function updateEstimate() {
  const form = $('[data-form=record]');
  if (!form) return;
  let copay = 0;
  form.querySelectorAll('.med').forEach((row) => {
    const med = medicines.find((m) => m.mid === Number($('[name=mid]', row).value));
    if (med && !med.is_nhi) copay += med.unit_price * Number($('[name=quantity]', row).value);
  });
  const fee = Number(form.reg_fee.value);
  $('#estimate').textContent = `掛號費 ${fee} ＋ 自費藥費 ${copay} ＝ ${fee + copay} 元`;
}

async function viewDoctorRecords() {
  return '<h2>看診紀錄</h2><p class="hint">由你撰寫的病歷。</p>' +
    recordCards(await api('GET', 'records', { did: state.did }), 'patient_name');
}

// ---------- 5. 管理員 ----------
// 新增和修改共用同一個表單：有 editing 就是修改
let editing = null;
let rowsById = {};

function adminForm(name, title, fields) {
  return `<form class="panel" data-form="${name}"><h3>${editing ? '修改' : '新增'}${title}</h3>
    <div class="fields">${fields}<button class="btn">${editing ? '儲存修改' : '新增'}</button>
    ${editing ? '<button type="button" class="btn line" data-act="stop-edit">不改了</button>' : ''}</div></form>`;
}
const editButton = (id) => `<button class="btn line" data-act="edit" data-id="${id}">修改</button>`;
const remember = (list, key) => { rowsById = Object.fromEntries(list.map((x) => [x[key], x])); };

async function viewSchedules() {
  const [list, doctors] = await Promise.all([api('GET', 'schedules'), api('GET', 'doctors')]);
  remember(list, 'schedule_id');
  const e = editing || {};
  const shifts = e.shift && !SHIFTS.includes(e.shift) ? [...SHIFTS, e.shift] : SHIFTS;
  return '<h2>班表</h2><p class="hint">同一位醫師在同一天的同一時段只能排一次。已有人掛號的班不能刪除。</p>' +
    adminForm('schedules', '班表', `
      <label>醫師<select name="did" ${editing ? 'disabled' : ''} required>${options(doctors, 'did', 'doctor_name', e.did)}</select></label>
      <label>日期<input name="work_date" type="date" value="${e.work_date || today()}" required></label>
      <label>時段<select name="shift">${shifts.map((s) => `<option ${s === e.shift ? 'selected' : ''}>${esc(s)}</option>`).join('')}</select></label>
      <label>名額<input name="max_quota" type="number" min="1" value="${e.max_quota || 20}" required></label>`) +
    table(['日期', '時段', '醫師', '#已掛號', '#名額', ''], list.sort(bySchedule).map((s) => `<tr class="${s.work_date < today() ? 'off' : ''}">
      <td>${dateLabel(s.work_date)}</td><td>${esc(s.shift)}</td><td>${esc(s.doctor_name)}</td>
      <td class="num">${s.booked_count}</td><td class="num">${s.max_quota}</td>
      <td class="act">${editButton(s.schedule_id)} <button class="btn danger" data-act="del-schedule" data-id="${s.schedule_id}"
        ${Number(s.booked_count) ? 'disabled' : ''}>刪除</button></td></tr>`), '還沒有班表。');
}

async function viewAllAppointments() {
  const list = (await api('GET', 'appointments')).sort(bySchedule);
  return '<h2>所有預約</h2><p class="hint">可以替病人取消預約。</p>' + table(['日期', '時段', '醫師', '病人', ''],
    list.map((a) => `<tr><td>${dateLabel(a.work_date)}</td><td>${esc(a.shift)}</td><td>${esc(a.doctor_name)}</td>
      <td>${esc(a.patient_name)}</td><td class="act">${cancelButton(a)}</td></tr>`), '還沒有預約。');
}

// 醫師和病人都只有編號和姓名，共用同一個畫面
const viewPeople = (name, title, idKey, nameKey) => async () => {
  const list = await api('GET', name);
  remember(list, idKey);
  return `<h2>${title}</h2><p class="hint">編號由系統自動產生。</p>` +
    adminForm(name, title, `<label>姓名<input name="${nameKey}" maxlength="100" value="${esc(editing?.[nameKey])}" required></label>`) +
    table(['編號', '姓名', ''], list.map((x) => `<tr><td>${x[idKey]}</td><td>${esc(x[nameKey])}</td>
      <td class="act">${editButton(x[idKey])}</td></tr>`), '還沒有資料。');
};

async function viewMedicines() {
  const list = await api('GET', 'medicines');
  remember(list, 'mid');
  const e = editing || { is_nhi: 1, is_active: 1 };
  const choose = (name, value, yes, no) => `<select name="${name}"><option value="1">${yes}</option><option value="0" ${value ? '' : 'selected'}>${no}</option></select>`;
  return '<h2>藥品</h2><p class="hint">改價不會影響舊病歷。不再使用的藥品請改成停用。</p>' +
    adminForm('medicines', '藥品', `
      <label>名稱<input name="medicine_name" maxlength="100" value="${esc(e.medicine_name)}" required></label>
      <label>單價<input name="unit_price" type="number" min="0" value="${e.unit_price ?? ''}" required></label>
      <label>付費方式${choose('is_nhi', e.is_nhi, '健保', '自費')}</label>
      ${editing ? `<label>狀態${choose('is_active', e.is_active, '啟用', '停用')}</label>` : ''}`) +
    table(['名稱', '#單價', '付費方式', '狀態', ''], list.map((m) => `<tr class="${m.is_active ? '' : 'off'}"><td>${esc(m.medicine_name)}</td>
      <td class="num">${m.unit_price}</td><td>${m.is_nhi ? '健保' : '自費'}</td><td>${m.is_active ? '啟用' : '停用'}</td>
      <td class="act">${editButton(m.mid)}</td></tr>`), '還沒有藥品。');
}

// ---------- 6. 每個身分有哪些分頁 ----------
const TABS = {
  patient: { 掛號: viewBooking, 我的預約: viewMyAppointments, 我的病歷: viewMyRecords },
  doctor: { 我的門診: viewClinic, 寫病歷: viewWriteRecord, 看診紀錄: viewDoctorRecords },
  admin: {
    班表: viewSchedules,
    預約: viewAllAppointments,
    醫師: viewPeople('doctors', '醫師', 'did', 'doctor_name'),
    病人: viewPeople('patients', '病人', 'pid', 'patient_name'),
    藥品: viewMedicines,
  },
};
const ID_KEY = { schedules: 'schedule_id', doctors: 'did', patients: 'pid', medicines: 'mid' };

// 病人還沒輸入編號時看到的畫面
const viewEnter = () => `<h2>你是哪位病人？</h2><p class="hint">測試資料有 1 張三、2 李四、3 王五。</p>
  <form class="panel" data-form="enter"><h3>已經有病人編號</h3><div class="fields">
    <label>病人編號<input name="pid" type="number" min="1" required></label><button class="btn">進入</button></div></form>
  <form class="panel" data-form="register"><h3>第一次來</h3><div class="fields">
    <label>姓名<input name="patient_name" maxlength="100" required></label><button class="btn">建立資料</button></div></form>`;

async function renderWho() {
  if (state.role === 'patient') {
    return state.pid ? `病人編號 ${state.pid} <button class="btn line" data-act="leave">換人</button>` : '';
  }
  if (state.role === 'doctor') {
    const doctors = await api('GET', 'doctors');
    if (!doctors.some((d) => d.did === state.did)) state.did = doctors[0]?.did ?? null;
    return `<label>目前醫師<select id="pick-doctor">${options(doctors, 'did', 'doctor_name', state.did)}</select></label>`;
  }
  return '';
}

// 重新畫整個畫面。drawing 用來丟掉太慢回來的舊結果
let drawing = 0;
async function render() {
  const turn = ++drawing;
  const tabs = TABS[state.role];
  if (!tabs[state.tab]) state.tab = Object.keys(tabs)[0];
  const needEnter = state.role === 'patient' && !state.pid;

  document.querySelectorAll('[data-role]').forEach((b) => {
    b.classList.toggle('on', b.dataset.role === state.role);
    b.setAttribute('aria-pressed', b.dataset.role === state.role);
  });
  $('#tabs').innerHTML = needEnter ? '' : Object.keys(tabs).map((name) =>
    `<button data-tab="${name}" class="${name === state.tab ? 'on' : ''}">${name}</button>`).join('');
  try {
    const who = await renderWho();
    const html = needEnter ? viewEnter() : await tabs[state.tab]();
    if (turn !== drawing) return;
    $('#who').innerHTML = who;
    $('#view').innerHTML = html;
    updateEstimate();
  } catch (err) {
    if (turn === drawing) $('#view').innerHTML = `<p class="empty">資料載入失敗：${esc(err.message)}</p>`;
  }
}

function go(changes) {
  Object.assign(state, changes);
  editing = null;
  for (const key of ['role', 'pid', 'did']) {
    if (state[key]) localStorage[key] = state[key]; else localStorage.removeItem(key);
  }
  return render();
}

// ---------- 7. 按鈕 ----------
const ACTIONS = {
  week: (b) => go({ weekStart: addDays(state.weekStart, Number(b.dataset.n)) }),
  leave: () => go({ pid: null }),
  visit: (b) => go({ tab: '寫病歷', visitPid: Number(b.dataset.pid) }),
  edit: (b) => { editing = rowsById[b.dataset.id]; window.scrollTo(0, 0); return render(); },
  'stop-edit': () => { editing = null; return render(); },
  'add-med': () => { $('#meds').insertAdjacentHTML('beforeend', medRow()); },
  'del-med': (b) => {
    if (document.querySelectorAll('.med').length === 1) return toast('至少要開一種藥', true);
    b.closest('.med').remove();
    updateEstimate();
  },
  async book(b) {
    if (!confirm(`要掛 ${b.dataset.text} 嗎？`)) return;
    await api('POST', 'appointments', { pid: state.pid, schedule_id: Number(b.dataset.id) });
    toast('掛號成功');
    await render();
  },
  async cancel(b) {
    if (!confirm('確定要取消這筆預約嗎？')) return;
    await api('DELETE', 'appointments', { pid: Number(b.dataset.pid), schedule_id: Number(b.dataset.id) });
    toast('已取消預約');
    await render();
  },
  async 'del-schedule'(b) {
    if (!confirm('確定要刪除這個班嗎？')) return;
    await api('DELETE', 'schedules', { schedule_id: Number(b.dataset.id) });
    toast('已刪除班表');
    await go({});
  },
};

document.addEventListener('click', async (event) => {
  const b = event.target.closest('button');
  if (!b) return;
  if (b.dataset.role) return go({ role: b.dataset.role, tab: null, visitPid: null });
  if (b.dataset.tab) return go({ tab: b.dataset.tab, visitPid: null });
  if (!b.dataset.act) return;
  try {
    await ACTIONS[b.dataset.act](b);
  } catch (err) {
    toast(err.message, true);
    if (b.dataset.act === 'book') render(); // 可能剛好被別人搶走，更新名額
  }
});

document.addEventListener('input', updateEstimate);
document.addEventListener('change', (event) => {
  if (event.target.id === 'pick-doctor') go({ did: Number(event.target.value), visitPid: null });
});

// ---------- 8. 表單 ----------
document.addEventListener('submit', async (event) => {
  event.preventDefault();
  const form = event.target;
  const name = form.dataset.form;
  const data = Object.fromEntries(new FormData(form));
  const submit = $('button:not([type=button])', form);
  submit.disabled = true; // 避免連按兩次送出兩筆
  try {
    if (name === 'enter') {
      await go({ pid: Number(data.pid), tab: null });
    } else if (name === 'register') {
      const p = await api('POST', 'patients', data);
      toast(`建立完成，你的病人編號是 ${p.pid}`);
      await go({ pid: p.pid, tab: null });
    } else if (name === 'record') {
      const prescriptions = [...form.querySelectorAll('.med')].map((row) => ({
        mid: Number($('[name=mid]', row).value),
        quantity: Number($('[name=quantity]', row).value),
        dosage: $('[name=dosage]', row).value,
      }));
      const r = await api('POST', 'records', { pid: Number(data.pid), did: state.did, reg_fee: Number(data.reg_fee), prescriptions });
      toast(`病歷已存檔，共 ${r.total_amount} 元`);
      await go({ tab: '看診紀錄', visitPid: null });
    } else if (editing) {
      await api('PUT', name, { ...editing, ...data, [ID_KEY[name]]: editing[ID_KEY[name]] });
      toast('已儲存修改');
      await go({});
    } else {
      await api('POST', name, data);
      toast('新增成功');
      await go({});
    }
  } catch (err) {
    toast(err.message, true);
  } finally {
    submit.disabled = false;
  }
});

render();
