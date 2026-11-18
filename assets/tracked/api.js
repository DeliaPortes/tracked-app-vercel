/**
 * TrackEd API Client
 * The Flutter WebView uses Laravel; the separate browser client retains its PHP API.
 */

const _isNativeApp = Boolean(window.TrackEdSecureStorage);
let API_BASE = _isNativeApp ? "" : "https://tracked-app-api.vercel.app/api";
let _apiConfigurationError = _isNativeApp
  ? "TrackEd API has not been configured."
  : null;
let _resolveApiReady;
const _apiReady = new Promise(resolve => {
  _resolveApiReady = resolve;
});
if (!_isNativeApp) _resolveApiReady();
let _token = null;
let _fcmToken = null;
let _secureStorageSequence = 0;
const _secureStorageRequests = new Map();

window.configureTrackedApiBaseUrl = function(baseUrl) {
  try {
    const value = typeof baseUrl === "string" ? baseUrl.trim() : "";
    if (!value) {
      throw new Error("TrackEd API is not configured. Rebuild with TRACKED_API_BASE_URL.");
    }

    const parsed = new URL(value);
    const isLocalHttp = parsed.protocol === "http:" &&
      ["localhost", "127.0.0.1"].includes(parsed.hostname);
    if ((parsed.protocol !== "https:" && !isLocalHttp) ||
        !parsed.pathname.replace(/\/+$/, "").endsWith("/api") ||
        parsed.search || parsed.hash) {
      throw new Error("TRACKED_API_BASE_URL must be an HTTPS Laravel /api URL (HTTP is allowed for localhost development).");
    }

    API_BASE = value.replace(/\/+$/, "");
    _apiConfigurationError = null;
  } catch (error) {
    _apiConfigurationError = error.message || "TrackEd API URL is invalid.";
  }
  _resolveApiReady();
};

window.resolveTrackedSecureStorage = function(response) {
  const pending = _secureStorageRequests.get(response?.id);
  if (!pending) return;
  _secureStorageRequests.delete(response.id);
  if (response.error) pending.reject(new Error(response.error));
  else pending.resolve(response.value);
};

function secureStorageRequest(action, value) {
  if (!window.TrackEdSecureStorage) {
    if (action === "read") {
      return Promise.resolve(sessionStorage.getItem("sg_token") || localStorage.getItem("sg_token"));
    }
    if (action === "write" && value) {
      localStorage.setItem("sg_token", value);
      sessionStorage.removeItem("sg_token");
    } else if (action === "session" && value) {
      sessionStorage.setItem("sg_token", value);
      localStorage.removeItem("sg_token");
    } else if (action === "delete") {
      sessionStorage.removeItem("sg_token");
      localStorage.removeItem("sg_token");
    }
    return Promise.resolve(null);
  }

  const id = `storage-${++_secureStorageSequence}`;
  return new Promise((resolve, reject) => {
    _secureStorageRequests.set(id, { resolve, reject });
    window.TrackEdSecureStorage.postMessage(JSON.stringify({ id, action, value }));
  });
}

window.addEventListener("tracked:fcm-token", (event) => {
  _fcmToken = typeof event.detail === "string" ? event.detail : null;
});

window.addEventListener("tracked:fcm-message", (event) => {
  const { title, body } = event.detail || {};
  const message = [title, body].filter(Boolean).join(": ");
  if (message && typeof toast === "function") toast(message, "info");
});

let _clickedActionButton = null;

document.addEventListener("click", event => {
  _clickedActionButton = event.target.closest("button");
  const clickedButton = _clickedActionButton;
  setTimeout(() => {
    if (_clickedActionButton === clickedButton) _clickedActionButton = null;
  }, 0);
}, true);

function beginActionLoading(path, method) {
  if (path === "/auth/login") return () => {};
  const button = _clickedActionButton;
  if (!button || !button.isConnected || button.disabled) return () => {};
  const originalHtml = button.innerHTML;
  const wasDisabled = button.disabled;
  const label = path === "/auth/logout" ? "Signing out" :
    method === "DELETE" ? "Deleting…" :
    path.includes("/messages") && method === "POST" ? "Sending…" : "Saving…";
  button.disabled = true;
  button.setAttribute("aria-busy", "true");
  button.innerHTML = `<span class="action-spinner" aria-hidden="true"></span>${label}`;
  return () => {
    if (!button.isConnected) return;
    button.innerHTML = originalHtml;
    button.disabled = wasDisabled;
    button.removeAttribute("aria-busy");
  };
}

// ── Core fetch wrapper ──────────────────────────────────────────────────────

async function apiFetch(path, options = {}) {
  const method = (options.method || "GET").toUpperCase();
  const finishLoading = method === "GET" ? () => {} : beginActionLoading(path, method);
  try {
    return await apiFetchRequest(path, options);
  } finally {
    finishLoading();
  }
}

async function apiFetchRequest(path, options = {}) {
  await _apiReady;
  if (_apiConfigurationError) throw new Error(_apiConfigurationError);

  const isFormData = typeof FormData !== "undefined" && options.body instanceof FormData;
  const headers = { "Accept": "application/json" };
  if (!isFormData) headers["Content-Type"] = "application/json";
  const token = await api.getToken();
  if (token) headers["Authorization"] = `Bearer ${token}`;

  let resp;
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 30000);

  try {
    resp = await fetch(`${API_BASE}${path}`, {
      ...options,
      signal: controller.signal,
      headers: { ...headers, ...(options.headers || {}) },
      body: options.body
        ? isFormData ? options.body : JSON.stringify(options.body)
        : undefined,
    });
  } catch (error) {
    if (controller.signal.aborted) {
      console.error("TrackEd API request timed out:", `${API_BASE}${path}`);
      throw new Error("The request took too long. Please try again.");
    }
    console.error("TrackEd API network/CORS failure:", {
      url: `${API_BASE}${path}`,
      message: error?.message || String(error),
    });
    throw new Error(
      "Cannot reach the TrackEd API. Check the connection, WebView CORS restrictions, or hosting security challenge."
    );
  } finally {
    clearTimeout(timeout);
  }

  const contentType = resp.headers.get("content-type") || "";
  const text = await resp.text();

  if (!contentType.includes("application/json")) {
    console.error("TrackEd API returned non-JSON:", {
      url: `${API_BASE}${path}`,
      status: resp.status,
      contentType,
      responsePreview: text.slice(0, 250),
    });
    throw new Error(
      `TrackEd API returned an unexpected response (HTTP ${resp.status}).`
    );
  }

  let data;
  try {
    data = JSON.parse(text);
  } catch {
    throw new Error("TrackEd API returned invalid JSON.");
  }

  if (!resp.ok) {
    const error = new Error(data.error || data.message || `API request failed (HTTP ${resp.status}).`);
    error.status = resp.status;
    throw error;
  }

  return data;
}

async function checkApiAvailability() {
  const controller = new AbortController();
  const timeout = setTimeout(() => controller.abort(), 8000);
  try {
    const response = await fetch(`${API_BASE}/`, { method: "GET", signal: controller.signal });
    return response.ok;
  } catch (error) {
    return false;
  } finally {
    clearTimeout(timeout);
  }
}

const api = {
  // ── Token ─────────────────────────────────────────────────────────────────
  async setToken(t, remember = false) {
    _token = t;
    await secureStorageRequest(t ? (remember ? "write" : "session") : "delete", t);
  },
  async getToken() {
    return _token;
  },
  hasToken() {
    return Boolean(_token);
  },
  async restoreToken() {
    if (_token) return _token;
    _token = await secureStorageRequest("read");
    return _token;
  },
  activate() { return secureStorageRequest("activate"); },
  getFcmToken() { return _fcmToken; },

  // ── Auth ──────────────────────────────────────────────────────────────────
  async login(email, password, remember = false) {
    const data = await apiFetch("/auth/login", { method: "POST", body: { email, password, remember } });
    await api.setToken(data.token, remember);
    return data; // { token, user }
  },
  async logout() {
    let requestError;
    if (_token) {
      try {
        await apiFetch("/auth/logout", { method: "POST" });
      } catch (error) {
        requestError = error;
      }
    }
    await api.setToken(null);
    if (requestError) throw requestError;
  },

  async forgotPassword(email) {
    return apiFetch("/auth/forgot-password", { method: "POST", body: { email } });
  },
  verifyPasswordResetCode(email, code) {
    return apiFetch("/auth/verify-reset-code", { method: "POST", body: { email, code } });
  },
  resetPassword(email, resetToken, password, passwordConfirmation) {
    return apiFetch("/auth/reset-password", {
      method: "POST",
      body: {
        email,
        reset_token: resetToken,
        password,
        password_confirmation: passwordConfirmation,
      },
    });
  },
  registerTeacher(data) {
    return apiFetch("/pending-teachers", { method: "POST", body: data });
  },
  getPendingTeachers() { return apiFetch("/pending-teachers"); },
  approveTeacher(id) {
    return apiFetch(`/pending-teachers/${id}/approve`, { method: "POST" });
  },
  rejectTeacher(id) {
    return apiFetch(`/pending-teachers/${id}/reject`, { method: "POST" });
  },

  // ── Me ────────────────────────────────────────────────────────────────────
  getMe()         { return apiFetch("/me"); },
  updateMe(data)  { return apiFetch("/me", { method: "PATCH", body: data }); },

  // ── Students ──────────────────────────────────────────────────────────────
  getStudents()       { return apiFetch("/students"); },
  addStudent(data)    { return apiFetch("/students",       { method: "POST", body: data }); },
  updateStudent(id,d) { return apiFetch(`/students/${id}`, { method: "PUT",  body: d    }); },
  deleteStudent(id)   { return apiFetch(`/students/${id}`, { method: "DELETE"           }); },

  // ── Teachers ──────────────────────────────────────────────────────────────
  getTeachers()       { return apiFetch("/teachers"); },
  addTeacher(data)    { return apiFetch("/teachers",       { method: "POST", body: data }); },
  updateTeacher(id,d) { return apiFetch(`/teachers/${id}`, { method: "PUT",  body: d    }); },
  deleteTeacher(id)   { return apiFetch(`/teachers/${id}`, { method: "DELETE"           }); },

  // ── Parents ───────────────────────────────────────────────────────────────
  getParents()       { return apiFetch("/parents"); },
  addParent(data)    { return apiFetch("/parents",       { method: "POST", body: data }); },
  updateParent(id,d) { return apiFetch(`/parents/${id}`, { method: "PUT",  body: d    }); },
  deleteParent(id)   { return apiFetch(`/parents/${id}`, { method: "DELETE"           }); },

  // ── Classes ───────────────────────────────────────────────────────────────
  getClasses()       { return apiFetch("/classes"); },
  addClass(data)     { return apiFetch("/classes",       { method: "POST", body: data }); },
  updateClass(id,d)  { return apiFetch(`/classes/${id}`, { method: "PUT",  body: d    }); },
  updateMySchoolYear(year) { return apiFetch("/classes/school-year", { method: "PATCH", body: { year } }); },
  deleteClass(id)    { return apiFetch(`/classes/${id}`, { method: "DELETE"           }); },

  // ── Grades ────────────────────────────────────────────────────────────────
  getGrades()                  { return apiFetch("/grades"); },
  updateGrade(sid,sub,scores)  { return apiFetch(`/grades/${sid}/${sub}`, { method:"PUT", body:{q1:scores[0],q2:scores[1],q3:scores[2],q4:scores[3]} }); },
  bulkUpdateGrades(grades, observations) { return apiFetch("/grades/bulk", { method:"PUT", body: { grades, observations } }); },

  // ── Attendance ────────────────────────────────────────────────────────────
  getAttendance()          { return apiFetch("/attendance"); },
  markAttendance(date, records) { return apiFetch("/attendance/mark", { method:"POST", body:{ date, records } }); },

  // ── Grade descriptions ─────────────────────────────────────────────────────
  getGradeDescriptions() { return apiFetch("/grade-descriptions"); },
  saveGradeDescriptions(quarter, descriptions) {
    return apiFetch("/grade-descriptions", {
      method: "PUT",
      body: { quarter, descriptions },
    });
  },

  // ── Messages ──────────────────────────────────────────────────────────────
  getMessages()       { return apiFetch("/messages"); },
  getMessagesAfter(id) { return apiFetch(`/messages?after=${encodeURIComponent(id)}`); },
  sendMessage(data)    { return apiFetch("/messages", { method:"POST", body:data }); },
  markRead(id)        { return apiFetch(`/messages/${id}/read`, { method:"PATCH" }); },
  deleteMessage(id)   { return apiFetch(`/messages/${id}`, { method:"DELETE" }); },
  deleteConversation(partnerRole, partnerId) {
    const query = new URLSearchParams({ partnerRole, partnerId: String(partnerId) });
    return apiFetch(`/messages?${query}`, { method:"DELETE" });
  },
  getMessageRecipients() { return apiFetch("/messages/recipients"); },
  updateMessage(id, body) { return apiFetch(`/messages/${id}`, { method:"PATCH", body:{ body } }); },

  // ── Announcements ─────────────────────────────────────────────────────────
  getAnnouncements()      { return apiFetch("/announcements"); },
  addAnnouncement(data)   { return apiFetch("/announcements",       { method:"POST", body: data }); },
  updateAnnouncement(id,d){ return apiFetch(`/announcements/${id}`, { method:"PUT",  body: d    }); },
  deleteAnnouncement(id)  { return apiFetch(`/announcements/${id}`, { method:"DELETE"           }); },

  // ── Assignments ───────────────────────────────────────────────────────────
  getAssignments()     { return apiFetch("/assignments"); },
  addAssignment(data)  { return apiFetch("/assignments", { method:"POST", body:data }); },
  updateAssignment(id,data) { return apiFetch(`/assignments/${id}`, { method:"PUT", body:data }); },
  deleteAssignment(id) { return apiFetch(`/assignments/${id}`, { method:"DELETE" }); },

  // ── Notifications ─────────────────────────────────────────────────────────
  getNotifications()       { return apiFetch("/notifications"); },
  markNotificationsRead()  { return apiFetch("/notifications/mark-read", { method:"POST" }); },
  getPendingTeachers()     { return apiFetch("/pending-teachers"); },

  // ── Dashboard ─────────────────────────────────────────────────────────────
  getDashboard() { return apiFetch("/dashboard"); },
};

// ── Sync STATE from API ──────────────────────────────────────────────────────
// Called once after login; populates STATE so existing render functions work.

async function syncStateFromAPI() {
  try {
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
    STATE.users = {};

    const unavailableResources = [];
    const readState = (resource, request) => request.catch(error => {
      console.error(`[TrackEd] Could not load ${resource} from the API:`, error);
      if (error.status !== 403) unavailableResources.push(resource);
      return null;
    });

    const [students, teachers, parents, classes, grades, attendance, messages, announcements, assignments, notifications, pendingTeachers, gradeDescriptions] =
      await Promise.all([
        readState("students", api.getStudents()),
        readState("teachers", api.getTeachers()),
        readState("parents", api.getParents()),
        readState("classes", api.getClasses()),
        readState("grades", api.getGrades()),
        readState("attendance", api.getAttendance()),
        readState("messages", api.getMessages()),
        readState("announcements", api.getAnnouncements()),
        readState("assignments", api.getAssignments()),
        readState("notifications", api.getNotifications()),
        readState("pending teacher applications", api.getPendingTeachers()),
        readState("grade descriptions", api.getGradeDescriptions()),
      ]);

    if (students)      STATE.students      = _mapStudents(students);
    if (STATE.currentUser?.role === "parent") resolveParentChildId(STATE.currentUser);
    if (teachers)      STATE.teachers      = _mapTeachers(teachers);
    if (parents)       STATE.parents       = _mapParents(parents);
    if (classes)       STATE.classes       = _mapClasses(classes);
    if (grades)        STATE.grades        = _presentationGrades(grades);
    if (gradeDescriptions) STATE.gradeDescriptions = _mapGradeDescriptions(gradeDescriptions);
    if (grades) {
      STATE.gradeObservations = grades.observations || {};
      STATE.grades = _presentationGrades(grades);
    }
    if (attendance) {
      STATE.attendance = Object.fromEntries(Object.entries(attendance).map(([studentId, record]) => {
        const { days, ...totals } = record;
        return [studentId, totals];
      }));
      STATE.attendanceDays = Object.fromEntries(Object.entries(attendance).map(([studentId, record]) => [studentId, record.days || {}]));
    }
    if (messages)      STATE.messages      = _mapMessages(messages);
    if (announcements) STATE.announcements = _mapAnnouncements(announcements);
    if (assignments) STATE.assignments = _mapAssignments(assignments);
    if (notifications) STATE.notifications = _mapNotifications(notifications);
    if (pendingTeachers) STATE.pendingTeachers = pendingTeachers.map(t => ({
      id: t.id, name: t.name, email: t.email, phone: t.phone,
      grade: t.grade, section: t.section, appliedDate: t.applied_date, status: t.status,
    }));

    if (unavailableResources.length) {
      console.warn("[TrackEd] Some API resources are unavailable:", unavailableResources);
    }
    console.log("[TrackEd] STATE synced from Laravel API.");
    return unavailableResources.length === 0;
  } catch (err) {
    console.error("[TrackEd] API data could not be loaded:", err);
    return false;
  }
}

// ── Field mappers (DB snake_case → frontend camelCase) ─────────────────────

function _mapStudents(rows) {
  return rows.map(s => ({
    id: s.id, lrn: s.lrn || '', name: s.name, grade: s.grade, section: s.section,
    gender: s.gender, parent: s.parent_name || s.parent || "",
    parentEmail: s.parent_email || s.parentEmail || "",
    parentId: s.parent_id || s.parentId || "",
    teacherId: s.teacher_id || s.teacherId || "",
    contact: s.contact, status: s.status, enrolled: s.enrolled,
  }));
}

function _mapTeachers(rows) {
  return rows.map(t => ({
    id: t.id, name: t.name, email: t.email, phone: t.phone,
    grade: t.grade, section: t.section, subjects: t.subjects,
    status: t.status, joined: t.joined,
  }));
}

function _mapParents(rows) {
  return rows.map(p => ({
    id: p.id, name: p.name, email: p.email, phone: p.phone,
    children: p.children || [],
  }));
}

function _mapClasses(rows) {
  return rows.map(c => ({
    id: c.id, grade: c.grade, section: c.section,
    teacherId: c.teacher_id || c.teacherId, year: c.year,
  }));
}

function _mapMessages(rows) {
  return rows.map(m => ({
    id: m.id,
    fromRole: m.fromRole || m.from_role,
    fromId:   m.fromId   || m.from_id,
    fromName: m.fromName || m.from_name,
    toRole:   m.toRole   || m.to_role,
    toId:     m.toId     || m.to_id,
    subject:  m.subject,
    body:     m.body || "",
    imageUrl: m.imageUrl || m.image_url || null,
    date:     m.date,
    time:     m.time,
    read:     m.read,
    studentId: m.studentId || m.student_id,
    thread:   m.thread || m.thread_id,
    hasAttachment: m.has_attachment === true || Number(m.has_attachment) === 1,
    attachmentName: m.attachment_name || null,
    attachmentMime: m.attachment_mime || null,
    status: "sent",
  }));
}

function _mapAnnouncements(rows) {
  return rows.map(a => ({
    id: a.id, title: a.title, body: a.body, date: a.date,
    audience: a.audience, author: a.author,
    priority: a.priority, authorRole: a.author_role || a.authorRole,
    category: a.category || "general",
    pinned: Boolean(Number(a.pinned)),
    canManage: Boolean(a.can_manage),
    authorUserId: a.created_by_user_id || a.authorUserId || null,
  }));
}

function _mapAssignments(rows) {
  return rows.map(assignment => ({
    id: assignment.id,
    title: assignment.title,
    subject: assignment.subject,
    description: assignment.description,
    assignmentDate: assignment.assignment_date || assignment.assignmentDate,
    dueDate: assignment.due_date || assignment.dueDate || null,
    workType: assignment.work_type || assignment.workType || "assignment",
    grade: assignment.grade,
    section: assignment.section,
    author: assignment.author,
    teacherId: assignment.teacher_id || assignment.teacherId,
  }));
}

function _mapGradeDescriptions(rows) {
  return Object.fromEntries(rows.map(row => [
    row.student_id,
    {
      ...(STATE.gradeDescriptions?.[row.student_id] || {}),
      [row.quarter]: row.description,
    },
  ]));
}

function _mapNotifications(rows) {
  return rows.map(n => ({
    id: n.id, title: n.title, body: n.body,
    time: n.time, type: n.type, read: Boolean(n.read),
  }));
}

function _presentationGrades(grades) {
  grades = grades?.grades || grades;
  return Object.fromEntries(Object.entries(grades || {}).map(([studentId, subjects]) => [
    studentId,
    Object.fromEntries(Object.entries(subjects || {}).map(([subject, scores]) => [
      subject,
      (Array.isArray(scores) ? scores : []).map(score => {
        const value = Number(score);
        return Number.isFinite(value) && value >= 0 && value <= 100 ? value : 0;
      }),
    ])),
  ]));
}

// ── API-backed overrides for STATE mutations ─────────────────────────────────
// These patch the save/delete functions used by script.js so they call the API
// AND update STATE in-place (keeping the UI reactive without a page reload).

function patchScriptWithAPI() {

  // ── Students ──────────────────────────────────────────────────────────────
  window._orig_saveStudent = window.saveStudent;
  window.saveStudent = async function() {
    const isTeacher = STATE.currentUser?.role === "teacher";
    const fn  = document.getElementById("sf-fn")?.value.trim();
    const ln  = document.getElementById("sf-ln")?.value.trim();
    const gr  = isTeacher ? STATE.currentUser.grade : document.getElementById("sf-gr")?.value;
    const sec = isTeacher ? STATE.currentUser.section : document.getElementById("sf-sec")?.value.trim();
    const lrn = document.getElementById("sf-lrn")?.value.trim();
    const gen = document.getElementById("sf-gen")?.value;
    const st  = document.getElementById("sf-st")?.value;
    const par = document.getElementById("sf-par")?.value.trim();
    const pe  = document.getElementById("sf-pe")?.value.trim();
    const con = document.getElementById("sf-con")?.value.trim();
    if (!fn || !ln || !gr || !sec || !gen || !par || !con) {
      toast("Please fill all required fields and make sure your class is assigned.", "error");
      return;
    }
    try {
      const s = await api.addStudent({ name:`${fn} ${ln}`, grade:gr, section:sec, gender:gen,
        lrn:lrn||null, status:st, parent:par, parentEmail:pe||"", contact:con });
      STATE.students.push(_mapStudents([s])[0]);
      closeModal();
      toast(`Student "${fn} ${ln}" added!`);
      if (typeof window.refreshStudentRows === "function") window.refreshStudentRows();
      else if (STATE.activeNav === "dashboard") nav("dashboard");
    } catch(e) { toast(e.message || "Failed to add student", "error"); }
  };

  window._orig_updateStudent = window.updateStudent;
  window.updateStudent = async function(id) {
    const fn = document.getElementById("ef-fn")?.value.trim();
    const ln = document.getElementById("ef-ln")?.value.trim();
    if (!fn || !ln) { toast("Name is required.", "error"); return; }
    const payload = {
      name:`${fn} ${ln}`,
      grade: document.getElementById("ef-gr")?.value,
      section: document.getElementById("ef-sec")?.value.trim(),
      gender: document.getElementById("ef-gen")?.value,
      status: document.getElementById("ef-st")?.value,
      parent: document.getElementById("ef-par")?.value.trim(),
      parentEmail: document.getElementById("ef-pe")?.value.trim(),
      contact: document.getElementById("ef-con")?.value.trim(),
    };
    try {
      const updated = await api.updateStudent(id, payload);
      const idx = STATE.students.findIndex(s => s.id === id);
      if (idx >= 0) STATE.students[idx] = _mapStudents([updated])[0];
      closeModal(); toast("Student updated!");
      if (STATE.activeNav === "students") nav("students");
    } catch(e) { toast(e.message || "Update failed", "error"); }
  };

  window._orig_deleteStudent = window.deleteStudent;
  window.deleteStudent = function(id, name) {
    showConfirm("Delete Student", `Remove <strong>${name}</strong>? This cannot be undone.`, async () => {
      try {
        await api.deleteStudent(id);
        const idx = STATE.students.findIndex(s => s.id === id);
        if (idx >= 0) STATE.students.splice(idx, 1);
        toast(`${name} removed.`);
        nav("students");
      } catch(e) { toast(e.message || "Delete failed", "error"); }
    });
  };

  // ── Teachers ──────────────────────────────────────────────────────────────
  window._orig_saveTeacher = window.saveTeacher;
  window.saveTeacher = async function() {
    const ti  = document.getElementById("tf-ti")?.value;
    const fn  = document.getElementById("tf-fn")?.value.trim();
    const ln  = document.getElementById("tf-ln")?.value.trim();
    const em  = document.getElementById("tf-em")?.value.trim();
    const ph  = document.getElementById("tf-ph")?.value.trim();
    const pw  = document.getElementById("tf-pw")?.value.trim();
    const gr  = document.getElementById("tf-gr")?.value;
    const sec = document.getElementById("tf-sec")?.value.trim();
    if (!fn || !ln || !em || !sec || !pw) { toast("Please fill all required fields.", "error"); return; }
    try {
      const t = await api.addTeacher({ name:`${ti} ${fn} ${ln}`, email:em, phone:ph||"", password:pw, grade:gr, section:sec });
      STATE.teachers.push(_mapTeachers([t])[0]);
      closeModal(); toast(`Teacher "${ti} ${fn} ${ln}" added!`);
      if (typeof window.refreshTeacherRows === "function") window.refreshTeacherRows();
      else nav("teachers");
    } catch(e) { toast(e.message || "Failed to add teacher", "error"); }
  };

  window._orig_updateTeacher = window.updateTeacher;
  window.updateTeacher = async function(id) {
    const payload = {
      name:    document.getElementById("etf-nm")?.value.trim(),
      email:   document.getElementById("etf-em")?.value.trim(),
      phone:   document.getElementById("etf-ph")?.value.trim(),
      grade:   document.getElementById("etf-gr")?.value,
      section: document.getElementById("etf-sec")?.value.trim(),
      status:  document.getElementById("etf-st")?.value,
    };
    try {
      const updated = await api.updateTeacher(id, payload);
      const idx = STATE.teachers.findIndex(t => t.id === id);
      if (idx >= 0) STATE.teachers[idx] = _mapTeachers([updated])[0];
      closeModal(); toast("Teacher updated!");
      if (typeof window.refreshTeacherRows === "function") window.refreshTeacherRows();
      else nav("teachers");
    } catch(e) { toast(e.message || "Update failed", "error"); }
  };

  window._orig_deleteTeacher = window.deleteTeacher;
  window.deleteTeacher = function(id, name) {
    showConfirm("Remove Teacher", `Remove <strong>${name}</strong>?`, async () => {
      try {
        await api.deleteTeacher(id);
        const idx = STATE.teachers.findIndex(t => t.id === id);
        if (idx >= 0) STATE.teachers.splice(idx, 1);
        toast(`${name} removed.`);
        if (typeof window.refreshTeacherRows === "function") window.refreshTeacherRows();
        else nav("teachers");
      } catch(e) { toast(e.message || "Delete failed", "error"); }
    });
  };

  // ── Parents ───────────────────────────────────────────────────────────────
  window._orig_saveParent = window.saveParent;
  window.saveParent = async function() {
    const name  = document.getElementById("pf-name")?.value.trim();
    const email = document.getElementById("pf-email")?.value.trim();
    const phone = document.getElementById("pf-phone")?.value.trim();
    const password = document.getElementById("pf-pass")?.value.trim();
    const child = document.getElementById("pf-child")?.value;
    if (!name || !email || !password) { toast("Name, email, and password are required.", "error"); return; }
    try {
      const p = await api.addParent({ name, email, password, phone:phone||"—", childId:child||null });
      STATE.parents.push(_mapParents([p])[0]);
      closeModal(); toast(`Parent ${name} added.`);
      if (typeof window.refreshParentRows === "function") window.refreshParentRows();
      else nav("parents");
    } catch(e) { toast(e.message || "Failed to add parent", "error"); }
  };

  window._orig_updateParent = window.updateParent;
  window.updateParent = async function(id) {
    const payload = {
      name:  document.getElementById("epf-name")?.value.trim(),
      email: document.getElementById("epf-email")?.value.trim(),
      phone: document.getElementById("epf-phone")?.value.trim(),
    };
    try {
      const updated = await api.updateParent(id, payload);
      const idx = STATE.parents.findIndex(p => p.id === id);
      if (idx >= 0) STATE.parents[idx] = _mapParents([updated])[0];
      closeModal(); toast("Parent updated.");
      if (typeof window.refreshParentRows === "function") window.refreshParentRows();
      else nav("parents");
    } catch(e) { toast(e.message || "Update failed", "error"); }
  };

  window._orig_deleteParent = window.deleteParent;
  window.deleteParent = function(id, name) {
    showConfirm("Delete Parent", `Remove <strong>${name}</strong>?`, async () => {
      try {
        await api.deleteParent(id);
        const idx = STATE.parents.findIndex(p => p.id === id);
        if (idx >= 0) STATE.parents.splice(idx, 1);
        toast(`${name} deleted.`);
        if (typeof window.refreshParentRows === "function") window.refreshParentRows();
        else nav("parents");
      } catch(e) { toast(e.message || "Delete failed", "error"); }
    });
  };

  // ── Classes ───────────────────────────────────────────────────────────────
  window._orig_saveClass = window.saveClass;
  window.saveClass = async function() {
    const gr  = document.getElementById("clf-gr")?.value;
    const sec = document.getElementById("clf-sec")?.value.trim();
    const tid = document.getElementById("clf-t")?.value;
    const yr  = document.getElementById("clf-yr")?.value.trim() || "2024-2025";
    if (!sec) { toast("Section name is required.", "error"); return; }
    try {
      const c = await api.addClass({ grade:gr, section:sec, teacherId:tid||null, year:yr });
      STATE.classes.push(_mapClasses([c])[0]);
      closeModal(); toast("Class added!"); nav("classes");
    } catch(e) { toast(e.message || "Failed to add class", "error"); }
  };

  window._orig_updateClass = window.updateClass;
  window.updateClass = async function(id) {
    const payload = {
      teacherId: document.getElementById("eclf-t")?.value || null,
      year:      document.getElementById("eclf-yr")?.value.trim(),
    };
    try {
      const updated = await api.updateClass(id, payload);
      const idx = STATE.classes.findIndex(c => c.id === id);
      if (idx >= 0) STATE.classes[idx] = _mapClasses([updated])[0];
      closeModal(); toast("Class updated!"); nav("classes");
    } catch(e) { toast(e.message || "Update failed", "error"); }
  };

  window._orig_deleteClass = window.deleteClass;
  window.deleteClass = function(id, name) {
    showConfirm("Delete Class", `Remove class <strong>${name}</strong>?`, async () => {
      try {
        await api.deleteClass(id);
        const idx = STATE.classes.findIndex(c => c.id === id);
        if (idx >= 0) STATE.classes.splice(idx, 1);
        toast(`${name} deleted.`); nav("classes");
      } catch(e) { toast(e.message || "Delete failed", "error"); }
    });
  };

  // ── Announcements ─────────────────────────────────────────────────────────
  window._orig_saveAnnouncement = window.saveAnnouncement;
  window.saveAnnouncement = async function() {
    const ti = document.getElementById("an-ti")?.value.trim();
    const bo = document.getElementById("an-bo")?.value.trim();
    const au = document.getElementById("an-au")?.value;
    const pr = document.getElementById("an-pr")?.value;
    const category = document.getElementById("an-cat")?.value || "general";
    const pinned = document.getElementById("an-pin")?.value === "1";
    if (!ti || !bo) { toast("Title and message are required.", "error"); return; }
    const button=document.querySelector(".modal-footer .btn-primary");
    await withButtonLoading(button,"Posting…",async()=>{
      try {
        const a = await api.addAnnouncement({ title:ti, body:bo, audience:au, priority:pr, category, pinned });
        STATE.announcements.unshift(_mapAnnouncements([a])[0]);
        closeModal(); toast("Announcement posted!"); nav("announcements");
      } catch(e) { toast(e.message || "Failed to post", "error"); }
    });
  };

  window._orig_updateAnnouncement = window.updateAnnouncement;
  window.updateAnnouncement = async function(id) {
    const payload = {
      title:    document.getElementById("ean-ti")?.value.trim(),
      body:     document.getElementById("ean-bo")?.value.trim(),
      audience: document.getElementById("ean-au")?.value,
      priority: document.getElementById("ean-pr")?.value,
      category: document.getElementById("ean-cat")?.value,
      pinned:   document.getElementById("ean-pin")?.value === "1",
    };
    const button=document.querySelector(".modal-footer .btn-primary");
    await withButtonLoading(button,"Saving…",async()=>{
      try {
        const updated = await api.updateAnnouncement(id, payload);
        const idx = STATE.announcements.findIndex(a => a.id === id);
        if (idx >= 0) STATE.announcements[idx] = _mapAnnouncements([updated])[0];
        closeModal(); toast("Announcement updated!"); nav("announcements");
      } catch(e) { toast(e.message || "Update failed", "error"); }
    });
  };

  window._orig_deleteAnnouncement = window.deleteAnnouncement;
  window.deleteAnnouncement = function(id) {
    showConfirm("Delete Announcement", "Permanently remove this announcement?", async () => {
      try {
        await api.deleteAnnouncement(id);
        const idx = STATE.announcements.findIndex(a => a.id === id);
        if (idx >= 0) STATE.announcements.splice(idx, 1);
        toast("Announcement deleted."); nav("announcements");
      } catch(e) { toast(e.message || "Delete failed", "error"); }
    });
  };

  // ── Grades save ───────────────────────────────────────────────────────────
  window._orig_saveGrades = window.saveGrades;
  window.saveGrades = async function() {
    if (typeof window._orig_saveGrades === "function") await window._orig_saveGrades();
  };

  // ── Attendance save ───────────────────────────────────────────────────────
  window._orig_saveAttendance = window.saveAttendance;
  // Patched inline in pgAttendance since it uses a closure — API call added there

  // ── Messages: send ────────────────────────────────────────────────────────
  window._orig_sendCompose = window.sendCompose;
  window.sendCompose = async function() {
    const u      = STATE.currentUser;
    const toVal  = document.getElementById("cm-to")?.value;
    const sub    = document.getElementById("cm-sub")?.value.trim();
    const body   = document.getElementById("cm-body")?.value.trim();
    const sid    = document.getElementById("cm-sid")?.value || null;
    if (!toVal)       { toast("Please select a recipient.", "error"); return; }
    if (!sub || !body){ toast("A subject and message are required.", "error"); return; }
    const [toRole, toId] = toVal.split("|");
    if (toId === "all") {
      if (u.role !== "admin" || !["teacher", "parent"].includes(toRole)) {
        toast("Only administrators can message all teachers or parents.", "error");
        return;
      }
      let result;
      try {
        result = await api.sendMessage({ toRole, toId, subject:sub, body, studentId:null });
      } catch (error) {
        toast(error.message || "The group message could not be sent.", "error");
        return;
      }
      let refreshError = null;
      try {
        STATE.messages = _mapMessages(await api.getMessages());
      } catch (error) {
        refreshError = error;
        console.error("[TrackEd] Group message was sent, but the inbox could not be refreshed:", error);
      }
      closeModal();
      nav("messages");
      toast(result.message || `Message sent to ${result.recipient_count} recipients.`);
      if (refreshError) {
        toast("Message sent, but the inbox could not be refreshed.", "error");
      }
      return;
    }
    const newMessage = {
      id:`pending-${Date.now()}`,
      fromRole:u.role,fromId:u.id,fromName:u.name,toRole,toId,
      subject:sub,body,
      date:new Date().toISOString().split("T")[0],
      time:new Date().toLocaleTimeString("en-PH",{hour:"2-digit",minute:"2-digit"}),
      read:false,studentId:sid,thread:null,status:"sending",
    };
    STATE.messages.unshift(newMessage);
    closeModal();
    nav("messages");
    window.openThread(toId,toRole);
    await window.retryOutgoingMessage(newMessage.id);
  };

  // ── Profile save ──────────────────────────────────────────────────────────
  window._orig_saveProfile = window.saveProfile;
  window.saveProfile = async function() {
    const u     = STATE.currentUser;
    const name  = document.getElementById("pf-name")?.value.trim();
    const email = document.getElementById("pf-email")?.value.trim();
    if (!name || !email) { toast("Name and email are required.", "error"); return; }
    const payload = { name, email };
    if (window._profilePic !== undefined) payload.avatar = window._profilePic || null;
    if (u.role === "admin") payload.school = document.getElementById("pf-school")?.value.trim() || null;
    if (u.role !== "admin") {
      const phone = document.getElementById("pf-phone")?.value.trim();
      if (phone && !/^\d{11}$/.test(phone)) { toast("Phone must be 11 digits.", "error"); return; }
      payload.phone = phone || null;
    }
    try {
      const updated = await api.updateMe(payload);
      Object.assign(STATE.currentUser, updated);
      if (u.role === "teacher") {
        const teacher = STATE.teachers.find(item => String(item.id) === String(u.linked_id || u.id));
        if (teacher) Object.assign(teacher, { name: updated.name, email: updated.email, phone: updated.phone });
      } else if (u.role === "parent") {
        const parent = STATE.parents.find(item => String(item.id) === String(u.linked_id || u.id));
        if (parent) Object.assign(parent, { name: updated.name, email: updated.email, phone: updated.phone });
        STATE.students.filter(student => String(student.parentId) === String(u.linked_id || u.id))
          .forEach(student => {
            student.parent = updated.name;
            student.parentEmail = updated.email;
          });
      }
      setTopbarAvatar(STATE.currentUser);
      document.getElementById("tb-name").textContent = STATE.currentUser.name;
      nav("profile");
      toast("Profile updated successfully.");
    } catch(e) {
      toast(e.message || "Profile could not be updated.", "error");
    }
  };

  if (window._trackedAdminRefreshTimer) clearInterval(window._trackedAdminRefreshTimer);
  if (STATE.currentUser?.role === "admin") {
    let refreshErrorReported = false;
    const refreshAdminData = async () => {
      if (document.visibilityState === "hidden") return;
      try {
        const [notifications, pendingTeachers] = await Promise.all([
          api.getNotifications(),
          api.getPendingTeachers(),
        ]);
        const previousPending = (STATE.pendingTeachers || [])
          .filter(teacher => teacher.status === "pending")
          .map(teacher => String(teacher.id)).sort().join("|");
        STATE.notifications = _mapNotifications(notifications);
        STATE.pendingTeachers = pendingTeachers.map(teacher => ({
          id: teacher.id, name: teacher.name, email: teacher.email, phone: teacher.phone,
          grade: teacher.grade, section: teacher.section,
          appliedDate: teacher.applied_date, status: teacher.status,
        }));
        const currentPending = STATE.pendingTeachers
          .map(teacher => String(teacher.id)).sort().join("|");
        updateUnreadBadge();
        refreshErrorReported = false;
        if (previousPending !== currentPending && STATE.activeNav === "approvals") {
          nav("approvals");
        }
      } catch (error) {
        if (!refreshErrorReported) {
          console.error("[TrackEd] Could not refresh admin notifications:", error);
          refreshErrorReported = true;
        }
      }
    };
    refreshAdminData();
    window._trackedAdminRefreshTimer = setInterval(refreshAdminData, 15000);
  }

  console.log("[TrackEd] API patches applied ✓");
}
