/**
 * TrackEd App Bootstrap — API integration patch
 * Loaded AFTER script.js and api.js.
 * Overrides doLogin / doLogout with API-backed versions,
 * then calls patchScriptWithAPI() to wire up all save/delete.
 */

// ── API-backed login ─────────────────────────────────────────────────────────
window.doLogin = async function() {
  const email    = document.getElementById("l-email").value.trim();
  const password = document.getElementById("l-pass").value.trim();
  const remember = document.getElementById("remember-me")?.checked === true;
  if (!email || !password) { toast("Email and password are required.", "error"); return; }

  const btn = document.querySelector(".login-cta");
  const idleLabel = btn?.textContent || "Sign In to TrackEd";
  if (btn) {
    btn.innerHTML = '<span class="login-spinner" aria-hidden="true"></span><span>Signing in…</span>';
    btn.disabled = true;
    btn.setAttribute("aria-busy", "true");
  }

  let user = null;

  try {
    // ── Try the backend API first ──────────────────────────────────────────
    const data = await api.login(email, password, remember);
    user = data.user;

    // Map API user fields → STATE.currentUser shape expected by script.js
    user.role     = user.role;
    user.id       = user.id;
    user.grade    = user.grade || null;
    user.section  = user.section || null;
    user.childId  = user.child_id || user.childId || null;
    user.teacherId = user.teacher_id || user.teacherId || null;

    // Sync entire state from the API
    STATE.currentUser = user;
    await syncStateFromAPI();
    console.log("[TrackEd] Logged in via API ✓");

  } catch (apiErr) {
    const localUser = Object.values(STATE.users).find(candidate =>
      candidate.email === email && candidate.password === password
    );
    if (!localUser) {
      if (btn) {
        btn.textContent = idleLabel;
        btn.disabled = false;
        btn.removeAttribute("aria-busy");
      }
      toast(apiErr.message || "TrackEd is currently unavailable.", "error");
      return;
    }
    if (localUser.role === "parent" &&
        !STATE.students.some(student => String(student.parentId) === String(localUser.id))) {
      if (btn) {
        btn.textContent = idleLabel;
        btn.disabled = false;
        btn.removeAttribute("aria-busy");
      }
      toast("Parent accounts must be linked to a student before signing in.", "error");
      return;
    }
    user = { ...localUser };
    STATE.currentUser = user;
  }

  try {
    if (remember) localStorage.setItem("sg_remembered_email", email);
    else localStorage.removeItem("sg_remembered_email");
  } catch (error) {
    console.warn("[TrackEd] Could not save Remember Me preference:", error);
  }

  if (btn) {
    btn.textContent = idleLabel;
    btn.disabled = false;
    btn.removeAttribute("aria-busy");
  }

  // ── Boot the app UI ───────────────────────────────────────────────────────
  document.getElementById("login-page").style.display = "none";
  document.getElementById("app").style.display = "flex";

  setTopbarAvatar(user);
  document.getElementById("tb-name").textContent = user.name;
  document.getElementById("tb-role").textContent =
    user.role.charAt(0).toUpperCase() + user.role.slice(1);

  buildSidebar(user.role);
  updateUnreadBadge();

  // Apply API patches so all future saves/deletes hit the backend
  patchScriptWithAPI();

  nav("dashboard");
};

function lockAppOffline() {
  let hasRememberedToken = false;
  try { hasRememberedToken = Boolean(localStorage.getItem("sg_token")); } catch (error) {
    console.warn("[TrackEd] Could not check the saved sign-in session:", error);
  }
  if (!hasRememberedToken) api.logout();
  STATE.currentUser = null;
  document.body.classList.remove("online-ready");
  document.body.classList.remove("session-restoring");
  document.body.classList.remove("session-data-loading");
  document.getElementById("app").style.display = "none";
  document.getElementById("login-page").style.display = "none";
  document.getElementById("offline-gate").classList.add("visible");
}

async function checkOnlineAccess() {
  const available = navigator.onLine !== false;
  const gate = document.getElementById("offline-gate");
  if (!available) {
    document.body.classList.remove("online-ready");
    gate.classList.add("visible");
    return false;
  }
  gate.classList.remove("visible");
  document.body.classList.add("online-ready");
  return true;
}

let sessionRestorePromise = null;
async function restoreSession() {
  if (sessionRestorePromise) return sessionRestorePromise;
  document.body.classList.add("session-restoring");
  sessionRestorePromise = (async () => {
    if (!await checkOnlineAccess()) {
      document.body.classList.remove("session-restoring");
      return false;
    }

    const token = api.getToken();
    if (!token) {
      document.getElementById("login-page").style.display = "grid";
      document.body.classList.remove("session-restoring");
      return false;
    }

    try {
      const user = await api.getMe();
      user.childId  = user.child_id || user.childId || null;
      user.teacherId = user.teacher_id || user.teacherId || null;
      STATE.currentUser = user;

      STATE.students = [];
      STATE.teachers = [];
      STATE.parents = [];
      STATE.classes = [];
      STATE.grades = {};
      STATE.gradeDescriptions = {};
      STATE.attendance = {};
      STATE.attendanceDays = {};
      STATE.messages = [];
      STATE.announcements = [];
      STATE.assignments = [];
      STATE.notifications = [];
      STATE.pendingTeachers = [];

      document.getElementById("login-page").style.display = "none";
      document.getElementById("app").style.display = "flex";
      document.body.classList.add("session-data-loading");

      setTopbarAvatar(user);
      document.getElementById("tb-name").textContent = user.name;
      document.getElementById("tb-role").textContent =
        user.role.charAt(0).toUpperCase() + user.role.slice(1);

      buildSidebar(user.role);
      updateUnreadBadge();
      patchScriptWithAPI();
      const content = document.getElementById("content");
      if (content) {
        content.innerHTML = '<div class="session-data-loading-message" role="status"><span class="login-spinner" aria-hidden="true"></span><span>Loading your school data…</span></div>';
      }
      const restoredUserId = user.id;
      syncStateFromAPI().then(loaded => {
        if (String(STATE.currentUser?.id) !== String(restoredUserId)) return;
        document.body.classList.remove("session-data-loading");
        if (!loaded) toast("Your session was restored, but school data could not be loaded. Please try again.", "error");
        nav("dashboard");
        console.log("[TrackEd] Auto-login from saved token ✓");
      }).catch(error => {
        if (String(STATE.currentUser?.id) !== String(restoredUserId)) return;
        document.body.classList.remove("session-data-loading");
        console.error("[TrackEd] Could not load school data after restoring the session:", error);
        toast("Your session was restored, but school data could not be loaded. Please try again.", "error");
        nav("dashboard");
      });
      return true;
    } catch (error) {
      console.warn("[TrackEd] Saved token invalid, clearing:", error.message);
      api.logout();
      document.getElementById("login-page").style.display = "grid";
      return false;
    } finally {
      document.body.classList.remove("session-restoring");
    }
  })().finally(() => {
    sessionRestorePromise = null;
  });
  return sessionRestorePromise;
}

window.checkOnlineAccess = restoreSession;
window.addEventListener("offline", lockAppOffline);
window.addEventListener("online", restoreSession);
restoreSession();
setInterval(async () => {
  if (document.getElementById("app").style.display === "flex" && navigator.onLine === false) {
    lockAppOffline();
  }
}, 60000);

window.doRegisterTeacher = async function() {
  const data = {
    name: document.getElementById("r-name")?.value.trim(),
    email: document.getElementById("r-email")?.value.trim(),
    password: document.getElementById("r-pass")?.value.trim(),
    phone: document.getElementById("r-phone")?.value.trim() || "",
    grade: document.getElementById("r-grade")?.value,
    section: document.getElementById("r-section")?.value.trim(),
  };
  if (!data.name || !data.email || !data.password || !data.grade || !data.section) {
    toast("Please fill all required fields.", "error");
    return;
  }
  try {
    const result = await api.registerTeacher(data);
    toast(result.message || "Registration submitted.");
    showLoginTab("login");
  } catch (err) {
    toast(err.message || "Registration failed.", "error");
  }
};

// ── API-backed logout ────────────────────────────────────────────────────────
window.doLogout = function() {
  api.logout();
  STATE.currentUser = null;
  document.body.classList.remove("session-data-loading");
  closeAllModals();
  document.getElementById("app").style.display = "none";
  document.getElementById("login-page").style.display = "grid";
  let rememberedEmail = "";
  try { rememberedEmail = localStorage.getItem("sg_remembered_email") || ""; } catch (error) {
    console.warn("[TrackEd] Could not load remembered email:", error);
  }
  document.getElementById("l-email").value = rememberedEmail;
  document.getElementById("l-pass").value  = "";
  document.getElementById("remember-me").checked = Boolean(rememberedEmail);
};

// ── API-backed forgot password ────────────────────────────────────────────────
window.submitForgotPassword = async function() {
  const email = document.getElementById("fp-email")?.value.trim();
  if (!email) {
    const inp = document.getElementById("fp-email");
    if (inp) inp.style.border = "1.5px solid #B52B2B";
    return;
  }
  document.getElementById("forgot-overlay")?.remove();

  const tc = document.getElementById("toast-container") || (() => {
    const el = document.createElement("div");
    el.id = "toast-container";
    el.style.cssText = "position:fixed;bottom:24px;right:24px;z-index:9999;display:flex;flex-direction:column;gap:8px";
    document.body.appendChild(el);
    return el;
  })();

  try {
    const data = await api.forgotPassword(email);
    const t = document.createElement("div");
    t.className = "toast toast-success";
    t.textContent = `✓ ${data.message || "Reset link sent to " + email}`;
    tc.appendChild(t); setTimeout(() => t.remove(), 3200);
  } catch(err) {
    const t = document.createElement("div");
    t.className = "toast toast-error";
    t.textContent = `✕ ${err.message || "No account found for " + email}`;
    tc.appendChild(t); setTimeout(() => t.remove(), 3200);
  }
};

const originalApproveTeacher = window.approveTeacher;
window.approveTeacher = async function(id) {
  try {
    const result = await api.approveTeacher(id);
    const pending = STATE.pendingTeachers?.find(t => t.id === id);
    if (pending) pending.status = "approved";
    toast(result.message || "Teacher approved.");
    nav("approvals");
  } catch (err) {
    toast(err.message || "Approval failed.", "error");
  }
};

const originalRejectTeacher = window.rejectTeacher;
window.rejectTeacher = function(id, name) {
  showConfirm("Reject Application", `Reject application from <strong>${name}</strong>?`, async () => {
    try {
      const result = await api.rejectTeacher(id);
      const pending = STATE.pendingTeachers?.find(t => t.id === id);
      if (pending) pending.status = "rejected";
      toast(result.message || "Application rejected.", "error");
      nav("approvals");
    } catch (err) {
      toast(err.message || "Rejection failed.", "error");
    }
  });
};
