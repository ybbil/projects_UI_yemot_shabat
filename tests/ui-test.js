"use strict";

const assert = require("node:assert/strict");
const { readFileSync } = require("node:fs");
const { join } = require("node:path");
const vm = require("node:vm");

class Element {
  constructor(tag) {
    this.tag = tag;
    this.children = [];
    this.attributes = {};
    this.events = {};
    this.dataset = {};
  }

  get childElementCount() {
    return this.children.length;
  }

  append(...items) {
    for (const item of items) {
      if (item.tag === "fragment") this.children.push(...item.children);
      else this.children.push(item);
    }
  }

  insertCell() {
    const cell = new Element("td");
    this.append(cell);
    return cell;
  }

  setAttribute(name, value) {
    this.attributes[name] = value;
  }

  removeAttribute(name) {
    delete this.attributes[name];
    delete this[name];
  }

  addEventListener(name, listener) {
    this.events[name] = listener;
  }
}

function makePanel() {
  const panel = new Element("section");
  const parts = new Map(["h2", ".more", ".status", ".table-wrap", "tbody", ".panel-actions"]
    .map((selector) => [selector, new Element(selector)]));
  panel.querySelector = (selector) => parts.get(selector);
  return panel;
}

async function run() {
  const tabs = new Element("div");
  const panels = new Element("div");
  const player = new Element("audio");
  player.paused = true;
  player.pause = () => { player.paused = true; };
  player.play = async () => { player.paused = false; };
  player.load = () => {};
  const selectors = {
    "#tabs": tabs,
    "#panels": panels,
    "#player": player,
    "#panel-template": { content: { firstElementChild: { cloneNode: makePanel } } },
  };

  const key = "x".repeat(43);
  const session = new Map();
  const paths = [];
  const requests = [];
  const location = new URL(`https://example.invalid/shabat/#access=${key}`);
  const context = vm.createContext({
    document: {
      querySelector: (selector) => selectors[selector],
      createElement: (tag) => new Element(tag),
      createDocumentFragment: () => new Element("fragment"),
    },
    URL, URLSearchParams, Headers, AbortController, DOMException, location,
    history: { replaceState: (_state, _title, path) => paths.push(path) },
    sessionStorage: { setItem: (name, value) => session.set(name, value), getItem: (name) => session.get(name) },
    fetch: async (url, options) => {
      const action = url.searchParams.get("action");
      requests.push({ action, tab: url.searchParams.get("tab"), options });
      return {
        ok: true,
        blob: async () => new Blob(["synthetic audio"]),
        json: async () => ({ items: [{ id: "fixture", number: 1 }], nextOffset: null }),
      };
    },
  });
  const source = readFileSync(join(__dirname, "..", "app.js"), "utf8");
  vm.runInContext(source, context);
  const nextTurn = () => new Promise((resolve) => setImmediate(resolve));
  await nextTurn();

  assert.equal(tabs.children.length, 7);
  assert.equal(session.get("shabbat-access"), key);
  assert.deepEqual(paths, ["/shabat/"]);
  assert.deepEqual(requests.map(({ action, tab }) => [action, tab]), [["approvals", "1"]]);

  const row = (index) => panels.children[index].querySelector("tbody").children[0];
  const controls = (index) => row(index).children.at(-1).children[0].children.map((control) => control.children[0]);
  assert.equal(row(0).children[0].textContent, 1);
  assert.equal(controls(0).length, 1);
  const personalLabel = controls(0)[0].children[1].children;
  assert.equal(personalLabel[0], "השמעת");
  assert.equal(personalLabel[1].tag, "br");
  assert.equal(personalLabel[2], "פרטים אישיים");

  tabs.children[6].events.click();
  await nextTurn();
  assert.equal(requests[1].action, "recordings");
  assert.equal(requests[1].tab, "7");
  assert.equal(controls(6).length, 2);
  const [answer, personal] = controls(6);
  assert.equal(answer.children[1].textContent, "השמעת הקלטה");
  assert.equal(personal.title, "השמעת פרטים אישיים");
  await answer.events.click();
  assert.deepEqual(JSON.parse(requests[2].options.body), { id: "fixture", kind: "recording" });
  assert.equal(answer.dataset.state, "playing");
  await personal.events.click();
  assert.deepEqual(JSON.parse(requests[3].options.body), { id: "fixture", kind: "personal" });
  assert.equal(requests[3].options.headers.get("X-Shabbat-Access"), key);
  assert.equal(answer.dataset.state, "idle");
  assert.equal(personal.dataset.state, "playing");
  tabs.children[0].events.click();
  assert.equal(requests.length, 4);
  assert.equal(personal.dataset.state, "idle");
  console.log("JavaScript UI tests passed.");
}

run().catch((error) => {
  console.error(error);
  process.exitCode = 1;
});
