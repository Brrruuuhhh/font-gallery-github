import { hasCyrillic, loadPreviewFont, previewStatus, updateSizeSlider } from './font-preview.js';

const storageKey = 'comparisonFonts';
const dataElement = document.getElementById('comparison-data');
const initial = dataElement ? JSON.parse(dataElement.textContent) : null;
let fonts = initial?.fonts ?? {};
let shownSelection = [];
let requested = [];
let pending = null;
let previousSelection = null;

function readSelection() {
  try {
    const stored = JSON.parse(sessionStorage.getItem(storageKey) || '[]');
    if (!Array.isArray(stored)) return [];
    return [...new Set(stored.filter((id) => typeof id === 'string' && /^[1-9][0-9]{0,8}$/.test(id)))].slice(0, 5);
  } catch {
    return [];
  }
}

function persistSelection(ids) {
  try {
    sessionStorage.setItem(storageKey, JSON.stringify(ids));
    return true;
  } catch {
    return false;
  }
}

function saveSelection(ids) {
  const saved = persistSelection(ids);
  if (initial) {
    updateAddress(ids);
    syncSelection(ids);
    return true;
  }
  if (!saved) alert('Браузер не разрешает сохранить выбор шрифтов в этой вкладке.');
  return saved;
}

function updateAddress(ids) {
  const url = new URL(location.href);
  if (ids.length) url.searchParams.set('ids', ids.join(','));
  else url.searchParams.delete('ids');
  if (url.href !== location.href) history.replaceState(history.state, '', url);
}

function loadComparisonCss(ids, signal) {
  const previous = document.getElementById('font-stylesheet');
  if (ids.length === 0) {
    previous?.remove();
    return Promise.resolve();
  }
  const link = document.createElement('link');
  link.rel = 'stylesheet';
  link.href = '/fonts.css?ids=' + ids.join(',');
  return new Promise((resolve, reject) => {
    const cancel = () => {
      link.remove();
      reject(new DOMException('Aborted', 'AbortError'));
    };
    signal.addEventListener('abort', cancel, { once: true });
    link.onload = () => {
      signal.removeEventListener('abort', cancel);
      previous?.remove();
      link.id = 'font-stylesheet';
      resolve();
    };
    link.onerror = () => {
      signal.removeEventListener('abort', cancel);
      link.remove();
      reject(new Error('Cannot load comparison styles'));
    };
    document.head.append(link);
  });
}

async function syncSelection(ids, initialData = null) {
  requested = ids;
  pending?.abort();
  const controller = new AbortController();
  pending = controller;
  const status = document.getElementById('comparison-status');
  try {
    let nextFonts = initialData;
    if (nextFonts === null) {
      status.textContent = ids.length ? 'Загрузка выбранных шрифтов…' : '';
      if (ids.length) {
        const response = await fetch('/comparison/fonts?ids=' + ids.join(','), { signal: controller.signal });
        if (!response.ok) throw new Error('Cannot load comparison');
        nextFonts = await response.json();
      } else {
        nextFonts = {};
      }
    }
    if (controller.signal.aborted) return;
    const available = ids.filter((id) => Object.hasOwn(nextFonts, id));
    if (initialData === null) await loadComparisonCss(available, controller.signal);
    if (controller.signal.aborted) return;
    fonts = nextFonts;
    shownSelection = available;
    status.textContent = available.length !== ids.length ? 'Некоторые выбранные шрифты больше не доступны.' : '';
    document.getElementById('comparison-clear').disabled = ids.length === 0;
    renderComparison();
  } catch (error) {
    if (!controller.signal.aborted) status.textContent = 'Не удалось загрузить сравнение. Обновите страницу.';
  }
}

function refreshButtons() {
  const selected = initial ? requested : readSelection();
  document.querySelectorAll('[data-compare-id]').forEach((button) => {
    const active = selected.includes(button.dataset.compareId);
    button.classList.toggle('active', active);
    button.setAttribute('aria-pressed', String(active));
    button.title = active ? 'Удалить из сравнения' : 'Добавить в сравнение';
    button.textContent = active ? '✓' : '＋';
  });
}

function element(tag, className, text = '') {
  const node = document.createElement(tag);
  node.className = className;
  node.textContent = text;
  return node;
}

function updateComparisonText(selected) {
  const input = document.getElementById('comparison-text');
  const selectedFonts = selected.map((id) => fonts[id]);
  const latinOnly = selectedFonts.filter((font) => !font.supportsCyrillic);
  if (latinOnly.length && hasCyrillic(input.value)) {
    const source = [...latinOnly, ...selectedFonts].find((font) =>
      /[A-Za-z]/.test(font.previewText) && !hasCyrillic(font.previewText));
    input.value = source ? source.previewText : 'The quick brown fox jumps over the lazy dog';
  }
}

function renderComparison() {
  if (!initial) return;
  const selected = shownSelection;
  const selectionKey = selected.join(',');
  const container = document.getElementById('comparison-cards');
  if (selectionKey !== previousSelection) {
    updateComparisonText(selected);
    container.replaceChildren(...selected.map(createComparisonCard));
    container.querySelectorAll('.comparison-card').forEach((card) => {
      loadPreviewFont(card.querySelector('.comparison-preview')).then((loaded) => {
        if (!card.isConnected) return;
        card.dataset.loadFailed = String(!loaded);
        updateComparisonPreview(card);
      });
    });
    previousSelection = selectionKey;
  }
  const slider = document.getElementById('comparison-size');
  const size = slider.value;
  updateSizeSlider(slider);
  document.getElementById('comparison-count').textContent = selected.length + '/5';
  document.getElementById('empty-state').classList.toggle('hidden', selected.length !== 0);
  document.getElementById('comparison-wrapper').classList.toggle('hidden', selected.length === 0);
  document.getElementById('comparison-language-note').textContent = selected.some((id) => !fonts[id].supportsCyrillic)
    ? 'В наборе есть шрифты без кириллицы. Для сравнения используйте текст на латинице.' : '';
  document.getElementById('size-label').textContent = size;
  document.querySelectorAll('[data-comparison-size]').forEach((button) => {
    button.classList.toggle('active', button.dataset.comparisonSize === size);
  });
  container.querySelectorAll('.comparison-card').forEach(updateComparisonPreview);
}

function updateComparisonPreview(card) {
  const font = fonts[card.dataset.fontId];
  const text = document.getElementById('comparison-text').value;
  const preview = card.querySelector('.comparison-preview');
  preview.textContent = text;
  preview.style.fontSize = document.getElementById('comparison-size').value + 'px';
  card.querySelector('.comparison-preview-status').textContent = previewStatus(text, font.supportsCyrillic, card.dataset.loadFailed === 'true');
}

function createComparisonCard(id) {
  const font = fonts[id];
  const card = element('article', 'comparison-card');
  card.dataset.fontId = id;
  const header = element('div', 'comparison-card-header');
  const description = element('div', '');
  description.append(element('h2', 'comparison-font-name', font.name), element('p', 'comparison-author', font.author));
  const remove = element('button', 'comparison-remove', '×');
  remove.type = 'button';
  remove.dataset.removeCompareId = id;
  remove.title = 'Удалить из сравнения';
  remove.setAttribute('aria-label', 'Удалить ' + font.name + ' из сравнения');
  header.append(description, remove);
  const preview = element('div', 'comparison-preview font-' + id);
  preview.style.fontWeight = font.weight;
  preview.style.fontStyle = font.style;
  const details = element('div', 'comparison-card-details');
  const tags = element('div', 'font-tags');
  font.tags.forEach((tag) => tags.append(element('span', 'tag', tag)));
  const metadata = element('p', 'comparison-metadata', font.license + ' · ' +
    (font.supportsCyrillic ? 'Латиница и кириллица' : 'Латиница'));
  details.append(tags, metadata);
  const status = element('p', 'comparison-preview-status');
  status.setAttribute('role', 'status');
  card.append(header, preview, details, status);
  return card;
}

document.addEventListener('click', (event) => {
  const compare = event.target.closest('[data-compare-id], [data-remove-compare-id]');
  if (compare) {
    const id = compare.dataset.compareId || compare.dataset.removeCompareId;
    let selected = initial ? [...requested] : readSelection();
    if (selected.includes(id)) {
      selected = selected.filter((value) => value !== id);
    } else {
      if (selected.length >= 5) {
        alert('Максимум 5 шрифтов для сравнения');
        return;
      }
      selected.push(id);
    }
    if (saveSelection(selected)) {
      refreshButtons();
    }
  }

  if (event.target.closest('#comparison-clear') && confirm('Очистить список сравнения?')) {
    saveSelection([]);
  }
  const sizeButton = event.target.closest('[data-comparison-size]');
  if (sizeButton) {
    document.getElementById('comparison-size').value = sizeButton.dataset.comparisonSize;
    renderComparison();
  }
});

if (initial) {
  document.getElementById('comparison-text').addEventListener('input', renderComparison);
  document.getElementById('comparison-size').addEventListener('input', renderComparison);
  const explicit = new URLSearchParams(location.search).has('ids');
  const ids = explicit ? initial.ids : readSelection();
  if (explicit) persistSelection(ids);
  else if (ids.length) updateAddress(ids);
  syncSelection(ids, explicit ? initial.fonts : null);
}
document.addEventListener('catalog:updated', refreshButtons);
refreshButtons();
