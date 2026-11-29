document.addEventListener('DOMContentLoaded', async () => {
  if (!(await window.studentAccountReady)) return;
  const session = await ApiClient.getSession();
  if (!session?.ok || session.role !== 'student') return;
  const header = document.getElementById('desktopProfileHeader');
  if (!header) return;
  const key = 'student-edit-notifications-seen:' + session.user_uid;
  let seen;
  try { seen = new Set(JSON.parse(localStorage.getItem(key) || '[]')); } catch (_) { seen = new Set(); }
  const host = document.createElement('div');
  host.id = 'studentNotificationBell';
  host.innerHTML = `<button type="button" class="notification-bell-toggle" aria-label="Edit request notifications" aria-expanded="false" aria-controls="studentBellPanel"><i class="fas fa-bell" aria-hidden="true"></i><span class="notification-bell-dot" hidden></span></button><section id="studentBellPanel" hidden aria-label="Edit request notifications"><h3>Edit request updates</h3><div class="notification-bell-list" aria-live="polite"></div></section>`;
  header.appendChild(host);
  const toggle = host.querySelector('button'), panel = host.querySelector('section'), list = host.querySelector('.notification-bell-list'), dot = host.querySelector('.notification-bell-dot');
  let notices = [], busy = false;
  const identity = n => JSON.stringify([n.id, n.request_id, n.event_type, n.created_at, n.procedure_key, n.case_no]);
  function render() {
    const unread = notices.some(n => !seen.has(identity(n)));
    dot.hidden = !unread;
    toggle.setAttribute('aria-label', unread ? 'Edit request notifications: new updates' : 'Edit request notifications');
    list.replaceChildren();
    if (!notices.length) list.textContent = 'No edit request decisions yet.';
    notices.forEach(n => {
      const item = document.createElement('button');
      item.type = 'button';
      item.className = 'notification-bell-item';
      const title = document.createElement('strong'), text = document.createElement('span');
      title.textContent = n.event_type === 'edit_request_approve' ? 'Edit request approved' : 'Edit request rejected';
      text.textContent = [n.procedure_type, n.case_no ? 'Case ' + n.case_no : '', n.remarks || n.message].filter(Boolean).join(' · ');
      item.append(title, text);
      item.onclick = () => { close(); switchTab('edit-requests'); };
      list.appendChild(item);
    });
  }
  function close() { panel.hidden = true; toggle.setAttribute('aria-expanded', 'false'); }
  toggle.onclick = () => {
    panel.hidden = !panel.hidden;
    toggle.setAttribute('aria-expanded', String(!panel.hidden));
    if (!panel.hidden) {
      notices.forEach(n => seen.add(identity(n)));
      try { localStorage.setItem(key, JSON.stringify([...seen].slice(-1000))); } catch (_) {}
      render();
    }
  };
  document.addEventListener('click', event => { if (!host.contains(event.target)) close(); });
  host.addEventListener('keydown', event => { if (event.key === 'Escape') { close(); toggle.focus(); } });
  async function refresh() {
    if (busy || document.hidden) return;
    busy = true;
    try {
      const data = await ApiClient.getNotificationHistory({student_id: session.user_uid});
      notices = data.filter(n => ['edit_request_approve', 'edit_request_reject'].includes(n.event_type));
      render();
    } catch (_) { if (!notices.length) list.textContent = 'Unable to load notifications. Please try again shortly.'; }
    finally { busy = false; }
  }
  await refresh();
  const timer = setInterval(refresh, 30000);
  document.addEventListener('visibilitychange', refresh);
  window.addEventListener('pagehide', () => clearInterval(timer), {once:true});
});
