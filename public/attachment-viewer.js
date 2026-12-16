/*
 * Visualizador de anexos: mostra o arquivo na própria tela, sem baixar nem abrir outra aba, com navegação entre os
 * anexos da task. A categoria (`preview`) e o endereço (`previewUrl`) vêm do servidor; nada é enviado a serviço externo.
 * Segurança: HTML roda num iframe sandbox sem allow-same-origin (origem opaca, sem acesso ao app); texto, num iframe
 * sandbox vazio; SVG só como <img>. Nenhum conteúdo de arquivo entra no DOM do app.
 */
window.AttachmentViewer = (() => {
  const HTML_SANDBOX = 'allow-scripts allow-popups allow-forms allow-modals';
  const LOAD_TIMEOUT_MS = 30000;
  const ICONS = {pdf:'📄', html:'🌐', htm:'🌐', mp4:'🎬', mov:'🎬', webm:'🎬', mp3:'🎵', wav:'🎵', zip:'🗜️', rar:'🗜️', '7z':'🗜️', xls:'📊', xlsx:'📊', csv:'📊',
    ppt:'📽️', pptx:'📽️', doc:'📝', docx:'📝', txt:'📝', json:'🧾', log:'🧾'};
  const KINDS = {image:'Imagem', pdf:'PDF', video:'Vídeo', audio:'Áudio', text:'Texto', html:'Página HTML'};

  const state = {files: [], index: 0, dialog: null, opener: null, timer: null};

  function escape(value) {
    return String(value ?? '').replace(/[&<>"']/g, char => ({'&':'&amp;', '<':'&lt;', '>':'&gt;', '"':'&quot;', "'":'&#39;'}[char]));
  }
  function fileSize(bytes) { return window.Attachments ? Attachments.fileSize(bytes) : `${Math.max(1, Math.round(bytes / 1024))} KB`; }
  function extensionOf(file) { return (file.extension || String(file.name || '').match(/\.([a-z0-9]{1,8})$/i)?.[1] || '').toLowerCase(); }

  /** Arquivos sem categoria do servidor (os nativos do Monday) só abrem na tela quando são imagem. */
  function normalize(file) {
    const preview = file.preview || (file.image ? 'image' : 'none');
    const previewUrl = file.previewUrl || (preview === 'image' ? file.url : null);
    return {name: file.name || 'arquivo', size: file.size || 0, extension: extensionOf(file), url: file.url, downloadUrl: file.downloadUrl || file.url,
      external: !file.downloadUrl, preview: previewUrl ? preview : 'none', previewUrl};
  }

  /** Link de outra origem (arquivo nativo do Monday): o `download` é ignorado, então abre fora do app em vez de no lugar dele. */
  function downloadTarget(link, file) {
    if (file.external) { link.target = '_blank'; link.rel = 'noopener'; } else { link.removeAttribute('target'); link.removeAttribute('rel'); }
  }

  function build() {
    const dialog = document.createElement('dialog');
    dialog.className = 'atv';
    dialog.setAttribute('aria-modal', 'true');
    dialog.setAttribute('aria-labelledby', 'atv-title');
    dialog.innerHTML = `<div class="atv-bar">
        <div class="atv-title"><b id="atv-title"></b><small data-atv-meta></small></div>
        <span class="atv-count" data-atv-count aria-live="polite"></span>
        <a class="atv-btn" data-atv-download download>⬇ Baixar</a>
        <button type="button" class="atv-btn" data-atv-close aria-label="Fechar visualizador" title="Fechar (Esc)">✕</button>
      </div>
      <div class="atv-stage" data-atv-stage>
        <button type="button" class="atv-nav" data-atv-step="-1" aria-label="Anexo anterior" title="Anterior (←)">‹</button>
        <div class="atv-content" data-atv-content></div>
        <button type="button" class="atv-nav" data-atv-step="1" aria-label="Próximo anexo" title="Próximo (→)">›</button>
      </div>`;
    dialog.addEventListener('click', event => {
      if (event.target.closest('[data-atv-close]') || event.target === dialog || event.target.matches('[data-atv-stage], [data-atv-content]')) { close(); return; }
      const step = event.target.closest('[data-atv-step]');
      if (step) go(state.index + Number(step.dataset.atvStep));
    });
    dialog.addEventListener('keydown', event => {
      if (event.target.matches('video, audio, input, textarea')) return;
      if (event.key === 'ArrowLeft') { event.preventDefault(); go(state.index - 1); }
      if (event.key === 'ArrowRight') { event.preventDefault(); go(state.index + 1); }
      if (event.key === 'Tab') trapFocus(event);
    });
    dialog.addEventListener('cancel', event => { event.preventDefault(); close(); });
    document.body.appendChild(dialog);
    return dialog;
  }

  /** O foco circula só pelos controles do visualizador (e pelo conteúdo, quando ele recebe foco). */
  function trapFocus(event) {
    const focusable = [...state.dialog.querySelectorAll('a[href], button:not([disabled]):not([hidden]), iframe, video, audio')].filter(node => node.offsetParent !== null);
    if (!focusable.length) return;
    const first = focusable[0];
    const last = focusable[focusable.length - 1];
    if (event.shiftKey && document.activeElement === first) { event.preventDefault(); last.focus(); }
    else if (!event.shiftKey && document.activeElement === last) { event.preventDefault(); first.focus(); }
  }

  function loading() {
    return '<div class="atv-loading" data-atv-loading role="status"><span class="atv-spinner" aria-hidden="true"></span><span>Carregando visualização…</span></div>';
  }

  function card(file, message) {
    const kind = (file.extension || 'arquivo').toUpperCase();
    return `<div class="atv-card">
        <span class="atv-card-icon" aria-hidden="true">${ICONS[file.extension] || '📎'}</span>
        <b>${escape(file.name)}</b>
        <small>${escape(kind)}${file.size ? ` · ${fileSize(file.size)}` : ''}</small>
        <p>${escape(message)}</p>
        <a class="atv-btn" href="${escape(file.downloadUrl)}" download ${file.external ? 'target="_blank" rel="noopener"' : ''}>⬇ Baixar</a>
      </div>`;
  }

  /** Conteúdo de cada categoria. O iframe de texto não pode nada; o de HTML roda script, mas numa origem opaca. */
  function media(file) {
    const url = escape(file.previewUrl);
    const name = escape(file.name);
    switch (file.preview) {
      case 'image': return `<img class="atv-media" src="${url}" alt="${name}">`;
      case 'video': return `<video class="atv-media" src="${url}" controls preload="metadata"></video>`;
      case 'audio': return `<audio class="atv-audio" src="${url}" controls preload="metadata"></audio>`;
      case 'pdf': return `<iframe class="atv-frame" src="${url}" title="${name}" style="background:#fff"></iframe>`;
      case 'text': return `<iframe class="atv-frame" src="${url}" title="${name}" sandbox="" referrerpolicy="no-referrer" style="background:#fff"></iframe>`;
      case 'html': return `<iframe class="atv-frame" src="${url}" title="${name}" sandbox="${HTML_SANDBOX}" referrerpolicy="no-referrer" style="background:#fff"></iframe>`;
      default: return '';
    }
  }

  function show() {
    const file = state.files[state.index];
    const dialog = state.dialog;
    const total = state.files.length;
    clearTimeout(state.timer);
    dialog.querySelector('#atv-title').textContent = file.name;
    dialog.querySelector('[data-atv-meta]').textContent = [KINDS[file.preview] || (file.extension || 'arquivo').toUpperCase(), file.size ? fileSize(file.size) : ''].filter(Boolean).join(' · ');
    dialog.querySelector('[data-atv-count]').textContent = total > 1 ? `${state.index + 1} de ${total}` : '';
    const download = dialog.querySelector('[data-atv-download]');
    download.href = file.downloadUrl;
    download.setAttribute('aria-label', `Baixar ${file.name}`);
    downloadTarget(download, file);
    dialog.querySelectorAll('[data-atv-step]').forEach(button => {
      const target = state.index + Number(button.dataset.atvStep);
      button.hidden = total < 2;
      button.disabled = target < 0 || target >= total;
    });
    const content = dialog.querySelector('[data-atv-content]');
    if (file.preview === 'none') {
      content.innerHTML = card(file, 'Este tipo de arquivo não pode ser exibido aqui. Baixe para abrir no seu computador.');
      return;
    }
    content.innerHTML = loading() + media(file);
    const element = content.querySelector('img, video, audio, iframe');
    const done = () => { clearTimeout(state.timer); content.querySelector('[data-atv-loading]')?.remove(); };
    const failed = () => {
      if (!content.contains(element)) return;
      clearTimeout(state.timer);
      content.innerHTML = card(file, 'Não foi possível carregar a visualização. Tente de novo ou baixe o arquivo.');
    };
    element.addEventListener(element.matches('video, audio') ? 'loadedmetadata' : 'load', done, {once: true});
    element.addEventListener('error', failed, {once: true});
    state.timer = setTimeout(() => { if (content.querySelector('[data-atv-loading]')) failed(); }, LOAD_TIMEOUT_MS);
  }

  function go(index) {
    if (index < 0 || index >= state.files.length || index === state.index) return;
    state.index = index;
    show();
  }

  /**
   * Abre o visualizador sobre a tela (inclusive sobre o modal da task) no anexo `index` da lista.
   *
   * @param {Array<{name: string, size?: number, extension?: string, url: string, downloadUrl?: string, preview?: string, previewUrl?: string|null, image?: boolean}>} files
   */
  function open(files, index = 0) {
    if (!files?.length) return;
    state.dialog = state.dialog || build();
    state.files = files.map(normalize);
    state.index = Math.min(Math.max(0, index), state.files.length - 1);
    if (!state.dialog.open) {
      state.opener = document.activeElement;
      state.dialog.showModal();
    }
    show();
    state.dialog.querySelector('[data-atv-close]').focus();
  }

  function close() {
    if (!state.dialog?.open) return;
    clearTimeout(state.timer);
    state.dialog.querySelector('[data-atv-content]').innerHTML = '';
    state.dialog.close();
    if (state.opener?.isConnected) state.opener.focus();
    state.opener = null;
  }

  return {open, close, isOpen: () => Boolean(state.dialog?.open)};
})();
