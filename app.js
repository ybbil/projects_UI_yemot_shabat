"use strict";

const names = [
  "קבלת שבת 10 דקות",
  "אמירת דברי תורה בסעודה",
  "אמירת ברכת המזון מתוך סידור",
  "עזרה בבית",
  "לימוד 45 דקות",
  "קריאת 15 פרקי תהילים",
  "השארת תשובה",
];

const tabList = document.querySelector("#tabs");
const panels = document.querySelector("#panels");
const template = document.querySelector("#panel-template");
const player = document.querySelector("#player");
const accessKey = readAccessKey();
let activeAudio = null;

function readAccessKey() {
  const linkKey = new URLSearchParams(location.hash.slice(1)).get("access");
  const valid = /^[A-Za-z0-9_-]{43}$/;
  try {
    if (linkKey && valid.test(linkKey)) {
      sessionStorage.setItem("shabbat-access", linkKey);
      history.replaceState(null, "", location.pathname + location.search);
      return linkKey;
    }
    const saved = sessionStorage.getItem("shabbat-access");
    return saved && valid.test(saved) ? saved : null;
  } catch {
    return linkKey && valid.test(linkKey) ? linkKey : null;
  }
}

function endpoint(action, tab) {
  const url = new URL("api.php", location.href);
  url.search = new URLSearchParams({ action, tab });
  return url;
}

async function request(url, options) {
  const headers = new Headers(options?.headers);
  if (accessKey) headers.set("X-Shabbat-Access", accessKey);
  const response = await fetch(url, { ...options, headers });
  if (!response.ok) {
    const details = await response.json().catch(() => null);
    throw new Error(details?.error || "טעינת הנתונים נכשלה.");
  }
  return response;
}

const tabs = names.map((name, position) => {
  const number = position + 1;
  const button = document.createElement("button");
  button.type = "button";
  button.className = "tab";
  button.id = `tab-${number}`;
  button.textContent = name;
  button.setAttribute("role", "tab");
  button.setAttribute("aria-controls", `panel-${number}`);
  button.addEventListener("click", () => selectTab(position));
  button.addEventListener("keydown", (event) => moveTab(event, position));
  tabList.append(button);

  const panel = template.content.firstElementChild.cloneNode(true);
  panel.id = `panel-${number}`;
  panel.setAttribute("aria-labelledby", button.id);
  panel.querySelector("h2").textContent = name;
  const more = panel.querySelector(".more");
  const tab = {
    number, button, panel, more, recordings: number === 7,
    status: panel.querySelector(".status"),
    table: panel.querySelector(".table-wrap"),
    rows: panel.querySelector("tbody"),
    actions: panel.querySelector(".panel-actions"),
    offset: 0, before: null, loading: false, started: false,
  };
  more.addEventListener("click", () => loadRows(tab));
  panels.append(panel);
  return tab;
});

function selectTab(position) {
  for (const [index, tab] of tabs.entries()) {
    const selected = index === position;
    tab.panel.hidden = !selected;
    tab.button.tabIndex = selected ? 0 : -1;
    tab.button.setAttribute("aria-selected", String(selected));
  }
  if (activeAudio && activeAudio.tab !== tabs[position]) stopAudio();
  if (!tabs[position].started) loadRows(tabs[position]);
}

function moveTab(event, position) {
  const positions = {
    ArrowLeft: (position + 1) % tabs.length,
    ArrowRight: (position + tabs.length - 1) % tabs.length,
    Home: 0,
    End: tabs.length - 1,
  };
  const next = positions[event.key];
  if (!Number.isInteger(next)) return;
  event.preventDefault();
  selectTab(next);
  tabs[next].button.focus();
}

function setStatus(element, text, error = false) {
  element.hidden = !text;
  element.textContent = text;
  element.dataset.error = String(error);
}

async function loadRows(tab) {
  if (tab.loading || tab.offset === null) return;
  tab.loading = true;
  tab.started = true;
  tab.more.disabled = true;
  setStatus(tab.status, tab.recordings ? "טוען הקלטות…" : "טוען אישורים…");
  const url = endpoint(tab.recordings ? "recordings" : "approvals", tab.number);
  url.searchParams.set("offset", tab.offset);
  if (tab.before !== null) url.searchParams.set("before", tab.before);
  try {
    const response = await request(url);
    const { items, nextOffset, nextBefore } = await response.json();
    const fragment = document.createDocumentFragment();
    for (const item of items) fragment.append(dataRow(tab, item));
    tab.rows.append(fragment);
    tab.offset = nextOffset;
    tab.before = nextBefore ?? null;
    tab.table.hidden = tab.rows.childElementCount === 0;
    tab.actions.hidden = nextOffset === null;
    tab.more.textContent = "טען עוד";
    const empty = tab.table.hidden && nextOffset === null;
    setStatus(tab.status, empty ? (tab.recordings ? "אין הקלטות בשלוחה זו" : "אין אישורים בשלוחה זו") : "");
  } catch (error) {
    tab.actions.hidden = false;
    tab.more.textContent = "נסה שוב";
    setStatus(tab.status, error.message, true);
  } finally {
    tab.loading = false;
    tab.more.disabled = false;
  }
}

function dataRow(tab, item) {
  const row = document.createElement("tr");
  const number = document.createElement("th");
  number.scope = "row";
  number.className = "row-number";
  number.textContent = item.number;
  row.append(number);
  for (const value of [item.phone, item.identity, item.date, item.time]) {
    const cell = row.insertCell();
    const text = document.createElement("bdi");
    text.dir = value ? "ltr" : "rtl";
    text.textContent = value || "לא זמין";
    cell.append(text);
  }

  const playback = document.createElement("div");
  playback.className = "playback";
  if (tab.recordings) playback.append(playbackControl(tab, item, "recording"));
  playback.append(playbackControl(tab, item, "personal"));
  row.insertCell().append(playback);
  return row;
}

function playbackControl(tab, item, kind) {
  const control = document.createElement("div");
  control.className = "audio-control";
  const button = document.createElement("button");
  button.className = "speaker";
  button.type = "button";
  const icon = document.createElement("span");
  icon.setAttribute("aria-hidden", "true");
  const label = document.createElement("span");
  if (kind === "personal") label.append("השמעת", document.createElement("br"), "פרטים אישיים");
  else label.textContent = "השמעת הקלטה";
  button.append(icon, label);
  const status = document.createElement("span");
  status.className = "audio-status";
  status.setAttribute("role", "status");
  status.hidden = true;
  const entry = { tab, item, kind, button, icon, status };
  showAudioAction(entry, "idle");
  button.addEventListener("click", () => toggleAudio(entry));
  control.append(button, status);
  return control;
}

function showAudioAction(entry, state) {
  const subject = entry.kind === "personal" ? "פרטים אישיים" : "הקלטה";
  const labels = {
    idle: ["🔊", `השמעת ${subject}`],
    loading: ["…", `טעינת ${subject}`],
    playing: ["⏸", `השהיית השמעת ${subject}`],
    paused: ["▶", `המשך השמעת ${subject}`],
  };
  const [icon, label] = labels[state];
  entry.icon.textContent = icon;
  entry.button.disabled = state === "loading";
  entry.button.dataset.state = state;
  const description = [entry.item.date, entry.item.time].filter(Boolean).join(" ");
  entry.button.setAttribute("aria-label", description ? `${label}, ${description}` : label);
  entry.button.title = label;
}

function stopAudio() {
  if (!activeAudio) return;
  const previous = activeAudio;
  activeAudio = null;
  previous.controller.abort();
  player.pause();
  player.removeAttribute("src");
  player.load();
  if (previous.url) URL.revokeObjectURL(previous.url);
  showAudioAction(previous, "idle");
  setStatus(previous.status, "");
}

async function toggleAudio(row) {
  if (activeAudio?.button === row.button) {
    if (!player.paused) {
      player.pause();
      showAudioAction(row, "paused");
    } else {
      try {
        await player.play();
        if (activeAudio?.button === row.button) showAudioAction(row, "playing");
      } catch {
        if (activeAudio?.button === row.button) showPlaybackError(row, "לא ניתן להמשיך בהשמעה.");
      }
    }
    return;
  }

  stopAudio();
  const entry = { ...row, controller: new AbortController(), url: null };
  activeAudio = entry;
  showAudioAction(entry, "loading");
  setStatus(entry.status, "טוען הקלטה…");
  try {
    const response = await request(endpoint("audio", row.tab.number), {
      method: "POST",
      headers: { "Content-Type": "application/json" },
      body: JSON.stringify({ id: row.item.id, kind: row.kind }),
      signal: entry.controller.signal,
    });
    const blob = await response.blob();
    if (activeAudio !== entry) return;
    entry.url = URL.createObjectURL(blob);
    player.src = entry.url;
    await player.play();
    if (activeAudio === entry) {
      showAudioAction(entry, "playing");
      setStatus(entry.status, "");
    }
  } catch (error) {
    if (activeAudio === entry) {
      const message = error instanceof DOMException ? "לא ניתן להשמיע את ההקלטה בדפדפן." : error.message;
      showPlaybackError(entry, message);
    }
  }
}

function showPlaybackError(entry, message) {
  stopAudio();
  setStatus(entry.status, message, true);
}

player.addEventListener("ended", stopAudio);
player.addEventListener("error", () => {
  if (activeAudio?.url && player.error) showPlaybackError(activeAudio, "לא ניתן להשמיע את ההקלטה בדפדפן.");
});

selectTab(0);
