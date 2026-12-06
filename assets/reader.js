const htmlNamespace = 'http://www.w3.org/1999/xhtml';
const svgNamespace = 'http://www.w3.org/2000/svg';
const htmlElements = new Set(('a abbr address article aside audio b bdi bdo blockquote br caption cite code col colgroup dd del details dfn div dl dt em figcaption figure footer h1 h2 h3 h4 h5 h6 header hgroup hr i img ins kbd li main mark nav ol p picture pre q rp rt ruby s samp section small source span strong sub summary sup table tbody td tfoot th thead time tr track u ul var video wbr').split(' '));
const svgElements = new Set(('svg g a title desc defs symbol path rect circle ellipse line polyline polygon text tspan image use clipPath mask marker pattern linearGradient radialGradient stop').split(' '));
const htmlAttributes = new Set(('id class title lang dir role alt width height hidden datetime start value reversed colspan rowspan scope headers type kind srclang label open').split(' '));
const svgAttributes = new Set(('id class role focusable viewBox xmlns preserveAspectRatio width height x y x1 x2 y1 y2 cx cy r rx ry d points dx dy text-anchor dominant-baseline font-family font-weight font-size fill fill-rule fill-opacity stroke stroke-width stroke-linecap stroke-linejoin stroke-dasharray stroke-opacity opacity transform clip-path clip-rule mask marker-start marker-end marker-mid offset stop-color stop-opacity gradientUnits gradientTransform patternUnits patternTransform patternContentUnits clipPathUnits maskUnits maskContentUnits markerWidth markerHeight markerUnits refX refY orient').split(' '));
const xml = new DOMParser();

function make(tag, label, className) {
  const node = document.createElement(tag);
  if (label) node.textContent = label;
  if (className) node.className = className;
  return node;
}

function locationWithinBook(source, href) {
  const split = href.indexOf('#');
  const target = split < 0 ? href : href.slice(0, split);
  if (/^(?:\s*[a-z][+a-z0-9.-]*:|\s*\/)|[?\\]/i.test(target)) return null;
  const parts = target ? source.split('/').slice(0, -1) : source.split('/');
  try {
    if (target) for (const encoded of target.split('/')) {
      const segment = decodeURIComponent(encoded);
      if (segment === '.') continue;
      if (segment === '..' && parts.length) parts.pop();
      else if (!segment || segment === '..' || /[\/\\?#:\x00-\x1f\x7f]/.test(segment)) return null;
      else parts.push(segment);
    }
    return { path: parts.join('/'), fragment: split < 0 ? '' : decodeURIComponent(href.slice(split + 1)) };
  } catch {
    return null;
  }
}

function memberUrl(endpoint, member) {
  const url = new URL(endpoint);
  url.searchParams.set('member', member);
  return url;
}

async function fetchMember(endpoint, member, signal) {
  const response = await fetch(memberUrl(endpoint, member), { signal, credentials: 'same-origin' });
  if (!response.ok) throw new Error('The book or one of its files is unavailable.');
  return response;
}

async function readDocument(endpoint, member, signal) {
  const data = await (await fetchMember(endpoint, member, signal)).text();
  const chapter = xml.parseFromString(data, 'application/xhtml+xml');
  if (chapter.querySelector('parsererror')) throw new Error('One of the book documents is invalid.');
  return chapter;
}

async function rewriteCSS(css, resolve) {
  const urls = /url\(\s*(?:"([^"]*)"|'([^']*)'|([^()\s]+))\s*\)/gi;
  // Linked chapter stylesheets are loaded separately. Nested imports stay disabled.
  css = css.replace(/@import\b[^;{}]*(?:;|$)/gi, '');
  const tokens = [...css.matchAll(urls)];
  const replacements = await Promise.all(tokens.map(async ([, double, single, unquoted]) => {
    const path = double ?? single ?? unquoted;
    if (/^#[a-z0-9_.:-]+$/i.test(path)) return `url("${path}")`;
    const url = await resolve(path, /^(?:font|image)\/|^application\/(?:font-woff|vnd\.ms-opentype)$/);
    return url ? `url("${url}")` : 'url("about:blank")';
  }));
  let result = '';
  let end = 0;
  tokens.forEach((token, i) => {
    result += css.slice(end, token.index) + replacements[i];
    end = token.index + token[0].length;
  });
  return result + css.slice(end);
}

function attributes(element, source, allowed) {
  for (const { name, value } of source.attributes) {
    if (allowed.has(name) || /^aria-[a-z-]+$/.test(name)) {
      // SVG presentation attributes can refer to local paint servers only.
      if (!/url\s*\(/i.test(value) || /^url\(\s*#[\w.:-]+\s*\)$/.test(value)) element.setAttribute(name, value);
    }
  }
}

async function renderChapter(endpoint, index, section, urls, signal) {
  const chapter = await readDocument(endpoint, section.path, signal);
  const staged = document.implementation.createHTMLDocument();
  const links = new Map();
  const pending = [];
  const resources = new Map();
  let resourceBytes = 0;

  function resolver(base) {
    return async function (href, expected, stream = false) {
      const ref = locationWithinBook(base, href);
      const type = ref && Object.hasOwn(index.files, ref.path) && index.files[ref.path];
      if (!type || !expected.test(type)) return '';
      if (stream) return memberUrl(endpoint, ref.path).href;
      if (!resources.has(ref.path)) {
        resourceBytes += index.sizes?.[ref.path] ?? 0;
        if (resources.size >= 150 || resourceBytes > 64 * 1024 * 1024) {
          throw new Error('This page has too many or too large embedded images or fonts.');
        }
        resources.set(ref.path, (async () => {
          const blob = await (await fetchMember(endpoint, ref.path, signal)).blob();
          signal.throwIfAborted();
          const url = URL.createObjectURL(blob);
          urls.push(url);
          return url;
        })());
      }
      return await resources.get(ref.path) + (ref.fragment ? `#${encodeURIComponent(ref.fragment)}` : '');
    };
  }

  const resolve = resolver(section.path);
  function resource(source, destination, input, output, type, stream = false) {
    if (!source.hasAttribute(input)) return;
    pending.push(resolve(source.getAttribute(input), type, stream).then((url) => {
      if (url) destination.setAttribute(output, url);
    }));
  }

  function copy(source) {
    if (source.nodeType === Node.TEXT_NODE || source.nodeType === Node.CDATA_SECTION_NODE) return staged.createTextNode(source.data);
    if (source.nodeType !== Node.ELEMENT_NODE) return null;
    const tag = source.localName;
    const svg = source.namespaceURI === svgNamespace;
    if (svg ? !svgElements.has(tag) : source.namespaceURI !== htmlNamespace || !htmlElements.has(tag)) return null;
    const element = svg ? staged.createElementNS(svgNamespace, tag) : staged.createElement(tag);
    attributes(element, source, svg ? svgAttributes : htmlAttributes);
    if (source.hasAttribute('style')) {
      pending.push(rewriteCSS(source.getAttribute('style'), resolve).then((css) => element.setAttribute('style', css)));
    }
    const href = source.getAttribute('href') ?? source.getAttributeNS('http://www.w3.org/1999/xlink', 'href');
    if (tag === 'a' && href) {
      const ref = locationWithinBook(section.path, href);
      if (ref) {
        const key = String(links.size);
        links.set(key, ref);
        element.setAttribute('data-epub-link', key);
        element.setAttribute('href', '#');
      }
    }
    if (svg && href && tag === 'image') {
      pending.push(resolve(href, /^image\//).then((url) => { if (url) element.setAttribute('href', url); }));
    }
    if (svg && href && tag === 'use' && /^#[\w.:-]+$/.test(href)) element.setAttribute('href', href);
    if (tag === 'img') resource(source, element, 'src', 'src', /^image\//);
    if (tag === 'video' || tag === 'audio') {
      element.setAttribute('controls', '');
      element.setAttribute('preload', 'metadata');
      element.setAttribute('controlslist', 'nodownload');
      element.setAttribute('playsinline', '');
      if (source.hasAttribute('loop')) element.setAttribute('loop', '');
      resource(source, element, 'src', 'src', /^(?:video|audio)\//, true);
      resource(source, element, 'poster', 'poster', /^image\//);
    }
    if (tag === 'source' && ['video', 'audio'].includes(source.parentElement?.localName)) {
      resource(source, element, 'src', 'src', /^(?:video|audio)\//, true);
    }
    if (tag === 'track') resource(source, element, 'src', 'src', /^text\/vtt$/, true);
    for (const child of source.childNodes) {
      const content = copy(child);
      if (content) element.append(content);
    }
    return element;
  }

  const body = chapter.getElementsByTagNameNS(htmlNamespace, 'body')[0];
  if (!body) throw new Error('One of the reading pages has no XHTML body.');
  attributes(staged.body, body, htmlAttributes);
  staged.documentElement.lang = chapter.documentElement.getAttribute('lang') || chapter.documentElement.getAttribute('xml:lang') || '';
  const direction = chapter.documentElement.getAttribute('dir');
  if (direction === 'rtl' || direction === 'ltr') staged.documentElement.dir = direction;
  const csp = staged.createElement('meta');
  csp.httpEquiv = 'Content-Security-Policy';
  csp.content = `default-src 'none'; style-src 'unsafe-inline'; img-src blob:; font-src blob:; media-src ${endpoint.origin}${endpoint.pathname}; base-uri 'none'; form-action 'none'`;
  staged.head.prepend(csp);
  const defaults = staged.createElement('style');
  defaults.textContent = index.layout === 'reflowable'
    ? 'html{overflow-wrap:anywhere;} body{max-width:75ch;margin:1.25rem auto;padding:0 1rem;font:1rem/1.6 system-ui,sans-serif;} img,svg,video{max-width:100%;height:auto} audio{max-width:100%} pre{white-space:pre-wrap;}'
    : 'html,body{width:100%;height:100%;overflow:hidden;} body{margin:0;}';
  staged.head.append(defaults);

  if (body.hasAttribute('style')) {
    pending.push(rewriteCSS(body.getAttribute('style'), resolve).then((css) => staged.body.setAttribute('style', css)));
  }
  for (const source of chapter.querySelectorAll('head style, body style, head link[rel="stylesheet"]')) {
    const style = staged.createElement('style');
    staged.head.append(style);
    if (source.localName === 'style') {
      pending.push(rewriteCSS(source.textContent, resolve).then((css) => { style.textContent = css; }));
    } else {
      const target = locationWithinBook(section.path, source.getAttribute('href') ?? '');
      if (target && Object.hasOwn(index.files, target.path) && index.files[target.path] === 'text/css') {
        pending.push((async () => {
          const stylesheet = await (await fetchMember(endpoint, target.path, signal)).text();
          style.textContent = await rewriteCSS(stylesheet, resolver(target.path));
        })());
      }
    }
  }
  for (const child of body.childNodes) {
    const content = copy(child);
    if (content) staged.body.append(content);
  }
  await Promise.all(pending);
  // Serializing generated style nodes must not permit a literal closing raw-text tag.
  for (const style of staged.head.querySelectorAll('style')) style.textContent = style.textContent.replace(/</g, '\\3c ');
  return { content: '<!doctype html>' + staged.documentElement.outerHTML, links };
}

async function start(root) {
  const endpoint = new URL(root.dataset.source, location.href);
  if (endpoint.origin !== location.origin) throw new Error('The book must be served by this WordPress site.');
  const response = await fetch(endpoint, { credentials: 'same-origin' });
  if (!response.ok) throw new Error('This book is unavailable.');
  const index = await response.json();
  const sections = index.sections;
  const fixed = index.layout === 'pre-paginated';
  const byPath = new Map(sections.map((section, number) => [section.path, number]));

  const toolbar = make('div', '', 'asteach-epub-toolbar');
  const previous = make('button', 'Previous');
  const next = make('button', 'Next');
  const jump = make('select');
  jump.setAttribute('aria-label', 'Contents');
  const smaller = make('button', fixed ? '−' : 'A−');
  smaller.setAttribute('aria-label', fixed ? 'Zoom out' : 'Smaller text');
  const reset = make('button', fixed ? 'Fit' : '100%');
  reset.setAttribute('aria-label', fixed ? 'Fit page' : 'Reset text size');
  const larger = make('button', fixed ? '+' : 'A+');
  larger.setAttribute('aria-label', fixed ? 'Zoom in' : 'Larger text');
  const label = make('span', '', 'asteach-epub-count');
  label.setAttribute('aria-live', 'polite');
  toolbar.append(previous, jump, next, smaller, reset, larger, label);
  const warnings = index.warnings.length ? make('p', index.warnings.join(' '), 'asteach-epub-warning') : null;
  const stage = make('div', '', `asteach-epub-stage asteach-epub-${fixed ? 'fixed' : 'reflow'}`);
  const canvas = make('div', '', 'asteach-epub-canvas');
  const status = make('p', '', 'asteach-epub-status');
  status.setAttribute('role', 'status');
  stage.append(canvas);
  root.replaceChildren(toolbar, ...(warnings ? [warnings] : []), status, stage);

  const entries = sections.map((section, number) => ({ position: number, fragment: '', label: fixed ? `Page ${number + 1}` : section.label || `Section ${number + 1}` }));
  const toc = [];
  let current = 0;
  let magnification = 1;
  let controller;
  let frame;
  let objectURLs = [];

  function displaySize() {
    if (!frame) return;
    if (fixed) {
      const { width, height } = sections[current];
      const scale = Math.min(stage.clientWidth / width, stage.clientHeight / height, 1) * magnification;
      canvas.style.width = `${width * scale}px`;
      canvas.style.height = `${height * scale}px`;
      frame.style.width = `${width}px`;
      frame.style.height = `${height}px`;
      frame.style.transform = `scale(${scale})`;
    } else if (frame.contentDocument?.body) {
      frame.contentDocument.documentElement.style.fontSize = `${magnification * 100}%`;
    }
  }

  function navigateKey(event) {
    if (event.defaultPrevented || event.altKey || event.ctrlKey || event.metaKey || event.shiftKey ||
        event.target.closest?.('button, select, input, a, video, audio, textarea')) return;
    const forward = index.direction === 'rtl' ? 'ArrowLeft' : 'ArrowRight';
    const backward = index.direction === 'rtl' ? 'ArrowRight' : 'ArrowLeft';
    if (event.key === forward || event.key === backward) {
      event.preventDefault();
      show(current + (event.key === forward ? 1 : -1));
    }
  }
  root.addEventListener('keydown', navigateKey);
  const observer = new ResizeObserver(displaySize);
  observer.observe(stage);

  function selectEntry(position, fragment) {
    const values = Array.from(jump.options);
    const option = values.find((value) => Number(value.dataset.position) === position && value.dataset.fragment === fragment) ||
      values.find((value) => Number(value.dataset.position) === position);
    if (option) jump.value = option.value;
  }

  async function show(position, fragment = '') {
    if (position < 0 || position >= sections.length) return;
    current = position;
    if (controller) controller.abort();
    controller = new AbortController();
    const { signal } = controller;
    const urls = [];
    if (frame) frame.remove();
    frame = null;
    objectURLs.forEach((url) => URL.revokeObjectURL(url));
    objectURLs = urls;
    status.textContent = 'Loading…';
    previous.disabled = current === 0;
    next.disabled = current === sections.length - 1;
    label.textContent = `${current + 1} / ${sections.length}`;
    selectEntry(position, fragment);
    try {
      const { content, links } = await renderChapter(endpoint, index, sections[position], urls, signal);
      if (signal.aborted) return;
      frame = make('iframe');
      frame.setAttribute('title', entries[position].label);
      frame.setAttribute('sandbox', 'allow-same-origin');
      frame.setAttribute('referrerpolicy', 'no-referrer');
      frame.setAttribute('allowfullscreen', '');
      frame.addEventListener('load', () => {
        if (signal.aborted) return;
        const doc = frame.contentDocument;
        doc.addEventListener('keydown', navigateKey);
        doc.addEventListener('click', (event) => {
          const link = event.target.closest?.('[data-epub-link]');
          if (!link) return;
          event.preventDefault();
          const target = links.get(link.dataset.epubLink);
          if (target && byPath.has(target.path)) {
            const chapterNumber = byPath.get(target.path);
            if (chapterNumber === current && target.fragment) {
              doc.getElementById(target.fragment)?.scrollIntoView();
            } else show(chapterNumber, target.fragment);
          }
        });
        displaySize();
        if (fragment) doc.getElementById(fragment)?.scrollIntoView();
        status.textContent = '';
      }, { once: true });
      frame.srcdoc = content;
      canvas.append(frame);
      stage.scrollTo(0, 0);
      displaySize();
    } catch (error) {
      if (!signal.aborted) {
        controller.abort();
        urls.forEach((url) => URL.revokeObjectURL(url));
        urls.length = 0;
        status.textContent = error.message || 'This page could not open.';
      }
    }
  }

  function choices() {
    jump.replaceChildren();
    for (const [name, list] of [['Book Contents', toc], [fixed ? 'Pages' : 'Sections', entries]]) {
      if (!list.length) continue;
      const group = make('optgroup');
      group.label = name;
      list.forEach(({ position, fragment, label: text }, i) => {
        const option = make('option', text);
        option.value = `${name}-${i}`;
        option.dataset.position = position;
        option.dataset.fragment = fragment;
        group.append(option);
      });
      jump.append(group);
    }
    selectEntry(current, '');
  }
  jump.addEventListener('change', () => {
    const { position, fragment } = jump.selectedOptions[0].dataset;
    show(Number(position), fragment);
  });
  previous.addEventListener('click', () => show(current - 1));
  next.addEventListener('click', () => show(current + 1));
  function resize(value) {
    magnification = Math.max(fixed ? 1 : 0.8, Math.min(fixed ? 3 : 2, value));
    displaySize();
  }
  smaller.addEventListener('click', () => resize(magnification - 0.2));
  reset.addEventListener('click', () => resize(1));
  larger.addEventListener('click', () => resize(magnification + 0.2));
  choices();
  show(0);

  if (index.nav) {
    try {
      const nav = await readDocument(endpoint, index.nav);
      const tocElement = Array.from(nav.querySelectorAll('nav')).find((item) =>
        (item.getAttributeNS('http://www.idpf.org/2007/ops', 'type') || '').split(/\s+/).includes('toc'));
      for (const link of tocElement?.querySelectorAll('a[href]') ?? []) {
        const target = locationWithinBook(index.nav, link.getAttribute('href'));
        const text = link.textContent.trim();
        if (target && text && byPath.has(target.path)) toc.push({ position: byPath.get(target.path), fragment: target.fragment, label: text });
      }
      choices();
    } catch {
      // The spine still provides navigation if the optional TOC is unavailable.
    }
  }
}

for (const reader of document.querySelectorAll('.asteach-epub-reader[data-source]')) {
  start(reader).catch((error) => reader.replaceChildren(make('p', error.message, 'asteach-epub-warning')));
}
