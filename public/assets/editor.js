(() => {
  'use strict';

  const DRAFT_KEY = 'site_eval_editor_draft_v1';
  const ALLOWED_IMG_EXT = ['jpg', 'jpeg', 'png', 'gif', 'webp'];

  const listEl = document.getElementById('questions-list');
  const alertEl = document.getElementById('editor-alert');
  const infoEl = document.getElementById('editor-info');
  const titleEl = document.getElementById('quiz-title');
  const statCountEl = document.getElementById('stat-count');
  const statPointsEl = document.getElementById('stat-points');
  const statTimeEl = document.getElementById('stat-time');

  /** @type {Array<any>} */
  let questions = [];
  /** @type {Map<string, File>} */
  const imageFiles = new Map();
  /** @type {Map<string, string>} */
  const objectUrls = new Map();
  /** @type {Record<string, string>} */
  let inlineImages = {};
  let nextUid = 1;

  function createEmptyQuestion(type = 'single') {
    return {
      uid: nextUid++,
      type,
      question: '',
      options: type === 'text' ? [] : ['Option 1', 'Option 2'],
      correct: type === 'text' ? [''] : [1],
      points: '1',
      image: '',
      time_limit: ''
    };
  }

  function showError(msg) {
    infoEl.style.display = 'none';
    alertEl.textContent = msg;
    alertEl.style.display = 'block';
    alertEl.scrollIntoView({ behavior: 'smooth', block: 'nearest' });
  }

  function showInfo(msg) {
    alertEl.style.display = 'none';
    infoEl.textContent = msg;
    infoEl.style.display = 'block';
  }

  function clearMessages() {
    alertEl.style.display = 'none';
    infoEl.style.display = 'none';
  }

  function escapeHtml(str) {
    return String(str ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  function saveDraft() {
    try {
      const payload = {
        title: titleEl.value,
        questions: questions.map(({ uid, ...rest }) => rest)
      };
      localStorage.setItem(DRAFT_KEY, JSON.stringify(payload));
    } catch (_) {
      // Ignorer si localStorage est plein ou indisponible
    }
  }

  function loadDraft() {
    try {
      const raw = localStorage.getItem(DRAFT_KEY);
      if (!raw) {
        return false;
      }
      const parsed = JSON.parse(raw);
      if (!parsed || !Array.isArray(parsed.questions) || parsed.questions.length === 0) {
        return false;
      }
      if (typeof parsed.title === 'string') {
        titleEl.value = parsed.title;
      }
      questions = parsed.questions.map((q) => normalizeQuestionShape(q));
      return true;
    } catch (_) {
      return false;
    }
  }

  function normalizeQuestionShape(q) {
    const type = ['single', 'multiple', 'text'].includes(q.type) ? q.type : 'single';
    let options = Array.isArray(q.options) ? q.options.map((o) => String(o ?? '')) : [];
    let correct = Array.isArray(q.correct) ? q.correct : (q.correct != null ? [q.correct] : []);

    if (type === 'text') {
      options = [];
      correct = correct.map((c) => String(c ?? ''));
      if (correct.length === 0) {
        correct = [''];
      }
    } else {
      if (options.length < 2) {
        while (options.length < 2) {
          options.push('Option ' + (options.length + 1));
        }
      }
      correct = correct
        .map((c) => parseInt(String(c), 10))
        .filter((n) => !Number.isNaN(n) && n >= 1 && n <= options.length);
      if (type === 'single') {
        correct = [correct[0] || 1];
      }
    }

    return {
      uid: nextUid++,
      type,
      question: String(q.question ?? ''),
      options,
      correct,
      points: q.points !== undefined && q.points !== null && q.points !== '' ? String(q.points) : '1',
      image: String(q.image ?? ''),
      time_limit: q.time_limit !== undefined && q.time_limit !== null && q.time_limit !== 0 ? String(q.time_limit) : ''
    };
  }

  function updateStats() {
    const count = questions.length;
    statCountEl.textContent = count + (count > 1 ? ' questions' : ' question');

    let totalPts = 0;
    let totalSec = 0;
    let untimed = 0;

    for (const q of questions) {
      const pts = parseFloat(String(q.points).replace(',', '.'));
      if (!Number.isNaN(pts) && pts > 0) {
        totalPts += pts;
      }
      const sec = parseInt(String(q.time_limit), 10);
      if (!Number.isNaN(sec) && sec > 0) {
        totalSec += sec;
      } else {
        untimed++;
      }
    }

    const ptsStr = Number.isInteger(totalPts) ? String(totalPts) : totalPts.toFixed(2).replace(/\.?0+$/, '').replace('.', ',');
    statPointsEl.textContent = ptsStr + (totalPts > 1 ? ' pts' : ' pt');

    if (totalSec === 0) {
      statTimeEl.textContent = 'Temps : sans limite';
    } else {
      const m = Math.floor(totalSec / 60);
      const s = totalSec % 60;
      const fmt = (m > 0 ? m + ' min ' : '') + (s > 0 ? s + ' s' : '');
      statTimeEl.textContent = 'Temps cumulé : ' + fmt.trim() + (untimed > 0 ? ` (+${untimed} libre)` : '');
    }
  }

  function getImagePreviewSrc(filename) {
    if (!filename) {
      return '';
    }
    const key = filename.toLowerCase();
    if (objectUrls.has(key)) {
      return objectUrls.get(key);
    }
    for (const [k, dataUrl] of Object.entries(inlineImages)) {
      if (k.toLowerCase() === key) {
        return dataUrl;
      }
    }
    return '';
  }

  function render() {
    listEl.innerHTML = '';

    questions.forEach((q, idx) => {
      const card = document.createElement('section');
      card.className = 'card editor-question-card';
      card.dataset.index = String(idx);

      const previewSrc = getImagePreviewSrc(q.image);
      const hasFileLoaded = Boolean(previewSrc);

      let answersHtml = '';
      if (q.type === 'text') {
        answersHtml = `
          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label">Réponses texte acceptées *</label>
            <div class="editor-options-wrap">
              ${q.correct.map((ans, aIdx) => `
                <div class="editor-option-row">
                  <input class="input" type="text" data-field="text-correct" data-aidx="${aIdx}" placeholder="Réponse attendue ${aIdx + 1}" value="${escapeHtml(ans)}">
                  <button type="button" class="btn btn-secondary btn-sm" data-action="del-text-correct" data-aidx="${aIdx}" ${q.correct.length <= 1 ? 'disabled' : ''} title="Supprimer">✕</button>
                </div>
              `).join('')}
            </div>
            <div style="margin-top:8px; display:flex; justify-content:space-between; align-items:center; flex-wrap:wrap; gap:8px;">
              <button type="button" class="btn btn-secondary btn-sm" data-action="add-text-correct">+ Ajouter une variante</button>
              <span class="form-hint" style="margin:0;">Casse, accents et espaces superflus sont ignorés automatiquement.</span>
            </div>
          </div>
        `;
      } else {
        const inputType = q.type === 'single' ? 'radio' : 'checkbox';
        answersHtml = `
          <div class="form-group" style="margin-bottom:0;">
            <label class="form-label">Propositions &amp; bonne(s) réponse(s) *</label>
            <div class="editor-options-wrap">
              ${q.options.map((opt, oIdx) => {
                const oneBased = oIdx + 1;
                const checked = q.correct.includes(oneBased) ? 'checked' : '';
                return `
                  <div class="editor-option-row">
                    <input type="${inputType}" name="correct_${q.uid}" data-field="option-correct" data-oidx="${oIdx}" ${checked} title="Marquer comme bonne réponse">
                    <input class="input" type="text" data-field="option-text" data-oidx="${oIdx}" placeholder="Proposition ${oneBased}" value="${escapeHtml(opt)}">
                    <button type="button" class="btn btn-secondary btn-sm" data-action="del-option" data-oidx="${oIdx}" ${q.options.length <= 2 ? 'disabled' : ''} title="Supprimer">✕</button>
                  </div>
                `;
              }).join('')}
            </div>
            <div style="margin-top:8px;">
              <button type="button" class="btn btn-secondary btn-sm" data-action="add-option">+ Ajouter une proposition</button>
            </div>
          </div>
        `;
      }

      card.innerHTML = `
        <div class="editor-q-header">
          <div style="display:flex; align-items:center; gap:10px; flex-wrap:wrap;">
            <span class="badge badge-blue">Question #${idx + 1}</span>
            <select class="select editor-type-select" data-field="type" aria-label="Type de question">
              <option value="single" ${q.type === 'single' ? 'selected' : ''}>QCM — Choix unique</option>
              <option value="multiple" ${q.type === 'multiple' ? 'selected' : ''}>QCM — Choix multiples</option>
              <option value="text" ${q.type === 'text' ? 'selected' : ''}>Réponse texte libre</option>
            </select>
          </div>
          <div class="actions-inline">
            <button type="button" class="btn btn-secondary btn-sm" data-action="move-up" ${idx === 0 ? 'disabled' : ''} title="Monter">↑</button>
            <button type="button" class="btn btn-secondary btn-sm" data-action="move-down" ${idx === questions.length - 1 ? 'disabled' : ''} title="Descendre">↓</button>
            <button type="button" class="btn btn-secondary btn-sm" data-action="duplicate" title="Dupliquer">Dupliquer</button>
            <button type="button" class="btn btn-danger btn-sm" data-action="delete" ${questions.length <= 1 ? 'disabled' : ''} title="Supprimer">Supprimer</button>
          </div>
        </div>

        <div class="form-group">
          <label class="form-label">Intitulé de la question *</label>
          <textarea class="input" rows="2" data-field="question" placeholder="Saisissez votre question...">${escapeHtml(q.question)}</textarea>
        </div>

        <div class="form-grid">
          <div class="form-group">
            <label class="form-label">Points</label>
            <input class="input" type="text" data-field="points" placeholder="1" value="${escapeHtml(q.points)}">
          </div>
          <div class="form-group">
            <label class="form-label">Temps alloué (secondes, optionnel)</label>
            <input class="input" type="number" min="0" max="86400" step="5" data-field="time_limit" placeholder="Vide = sans limite (ex : 45)" value="${escapeHtml(q.time_limit)}">
          </div>
        </div>

        <div class="form-group editor-image-box">
          <label class="form-label">Image associée (optionnel)</label>
          <div class="editor-image-controls">
            <input class="input" type="text" data-field="image" placeholder="Ex : schema.png" value="${escapeHtml(q.image)}">
            <label class="btn btn-secondary btn-sm" style="cursor:pointer; white-space:nowrap;">
              Choisir une image…
              <input type="file" data-field="image-file" accept=".jpg,.jpeg,.png,.gif,.webp,image/jpeg,image/png,image/gif,image/webp" hidden>
            </label>
            ${q.image ? `<button type="button" class="btn btn-secondary btn-sm" data-action="clear-image">Retirer</button>` : ''}
          </div>
          <span class="form-hint">
            Formats acceptés : <code>jpg</code>, <code>jpeg</code>, <code>png</code>, <code>gif</code>, <code>webp</code> (nom de fichier uniquement, sans chemin). Sélectionner un fichier remplit son nom et l'inclut automatiquement dans le ZIP All-in-One.
          </span>
          ${hasFileLoaded ? `
            <div class="editor-img-preview">
              <img src="${previewSrc}" alt="Aperçu ${escapeHtml(q.image)}">
              <span class="badge badge-green">Fichier prêt pour le ZIP : ${escapeHtml(q.image)}</span>
            </div>
          ` : (q.image ? `
            <div class="editor-img-preview">
              <span class="badge badge-amber">Nom saisi manuellement (sélectionnez le fichier image si vous exportez en ZIP)</span>
            </div>
          ` : '')}
        </div>

        ${answersHtml}
      `;

      listEl.appendChild(card);
    });

    updateStats();
    saveDraft();
  }

  // Délégation d'événements sur la liste des questions
  listEl.addEventListener('input', (e) => {
    const target = e.target;
    const card = target.closest('.editor-question-card');
    if (!card) return;
    const idx = parseInt(card.dataset.index, 10);
    const q = questions[idx];
    if (!q) return;

    const field = target.dataset.field;
    if (field === 'question') {
      q.question = target.value;
    } else if (field === 'points') {
      q.points = target.value;
      updateStats();
    } else if (field === 'time_limit') {
      q.time_limit = target.value;
      updateStats();
    } else if (field === 'image') {
      q.image = target.value.trim();
    } else if (field === 'option-text') {
      const oIdx = parseInt(target.dataset.oidx, 10);
      q.options[oIdx] = target.value;
    } else if (field === 'text-correct') {
      const aIdx = parseInt(target.dataset.aidx, 10);
      q.correct[aIdx] = target.value;
    }
    saveDraft();
  });

  listEl.addEventListener('change', (e) => {
    const target = e.target;
    const card = target.closest('.editor-question-card');
    if (!card) return;
    const idx = parseInt(card.dataset.index, 10);
    const q = questions[idx];
    if (!q) return;

    const field = target.dataset.field;
    if (field === 'type') {
      const newType = target.value;
      q.type = newType;
      if (newType === 'text') {
        q.options = [];
        q.correct = [''];
      } else {
        if (q.options.length < 2) {
          q.options = ['Option 1', 'Option 2'];
        }
        if (newType === 'single') {
          q.correct = [q.correct[0] && q.correct[0] <= q.options.length ? q.correct[0] : 1];
        } else {
          q.correct = q.correct.filter((n) => typeof n === 'number' && n >= 1 && n <= q.options.length);
          if (q.correct.length === 0) q.correct = [1];
        }
      }
      render();
    } else if (field === 'option-correct') {
      const oneBased = parseInt(target.dataset.oidx, 10) + 1;
      if (q.type === 'single') {
        q.correct = [oneBased];
      } else {
        if (target.checked) {
          if (!q.correct.includes(oneBased)) q.correct.push(oneBased);
        } else {
          q.correct = q.correct.filter((n) => n !== oneBased);
        }
        q.correct.sort((a, b) => a - b);
      }
      saveDraft();
    } else if (field === 'image') {
      render();
    } else if (field === 'image-file') {
      const file = target.files && target.files[0];
      if (!file) return;
      const ext = file.name.split('.').pop().toLowerCase();
      if (!ALLOWED_IMG_EXT.includes(ext)) {
        showError(`Image « ${file.name} » : format non supporté (attendu : jpg, jpeg, png, gif, webp).`);
        target.value = '';
        return;
      }
      clearMessages();
      const key = file.name.toLowerCase();
      imageFiles.set(key, file);
      if (objectUrls.has(key)) {
        URL.revokeObjectURL(objectUrls.get(key));
      }
      objectUrls.set(key, URL.createObjectURL(file));
      q.image = file.name;
      render();
    }
  });

  listEl.addEventListener('click', (e) => {
    const btn = e.target.closest('button[data-action]');
    if (!btn) return;
    const card = btn.closest('.editor-question-card');
    if (!card) return;
    const idx = parseInt(card.dataset.index, 10);
    const q = questions[idx];
    if (!q) return;

    const action = btn.dataset.action;
    if (action === 'delete' && questions.length > 1) {
      questions.splice(idx, 1);
      render();
    } else if (action === 'duplicate') {
      const clone = JSON.parse(JSON.stringify(q));
      clone.uid = nextUid++;
      questions.splice(idx + 1, 0, clone);
      render();
    } else if (action === 'move-up' && idx > 0) {
      [questions[idx - 1], questions[idx]] = [questions[idx], questions[idx - 1]];
      render();
    } else if (action === 'move-down' && idx < questions.length - 1) {
      [questions[idx + 1], questions[idx]] = [questions[idx], questions[idx + 1]];
      render();
    } else if (action === 'add-option') {
      q.options.push('Option ' + (q.options.length + 1));
      render();
    } else if (action === 'del-option' && q.options.length > 2) {
      const oIdx = parseInt(btn.dataset.oidx, 10);
      const removed = oIdx + 1;
      q.options.splice(oIdx, 1);
      q.correct = q.correct
        .filter((n) => n !== removed)
        .map((n) => (n > removed ? n - 1 : n));
      if (q.type === 'single' && q.correct.length === 0) {
        q.correct = [1];
      }
      render();
    } else if (action === 'add-text-correct') {
      q.correct.push('');
      render();
    } else if (action === 'del-text-correct' && q.correct.length > 1) {
      const aIdx = parseInt(btn.dataset.aidx, 10);
      q.correct.splice(aIdx, 1);
      render();
    } else if (action === 'clear-image') {
      q.image = '';
      render();
    }
  });

  document.getElementById('btn-add-question').addEventListener('click', () => {
    questions.push(createEmptyQuestion('single'));
    render();
    const cards = listEl.querySelectorAll('.editor-question-card');
    if (cards.length > 0) {
      cards[cards.length - 1].scrollIntoView({ behavior: 'smooth', block: 'nearest' });
    }
  });

  titleEl.addEventListener('input', saveDraft);

  document.getElementById('btn-reset-editor').addEventListener('click', () => {
    if (!confirm('Réinitialiser l\'éditeur et repartir d\'un QCM vierge ?')) return;
    titleEl.value = '';
    questions = [createEmptyQuestion('single')];
    inlineImages = {};
    imageFiles.clear();
    clearMessages();
    render();
  });

  // Charger un fichier existant (.csv, .json, .zip)
  document.getElementById('load-existing-file').addEventListener('change', async (e) => {
    const file = e.target.files && e.target.files[0];
    if (!file) return;
    clearMessages();

    const fd = new FormData();
    fd.append('csrf_token', window.EDITOR_CSRF);
    fd.append('action', 'parse_existing');
    fd.append('source_file', file);

    try {
      const res = await fetch('/trainer/editor.php', { method: 'POST', body: fd });
      const data = await res.json();
      if (!res.ok || !data.ok) {
        throw new Error(data.error || 'Impossible de charger ce fichier.');
      }
      questions = data.questions.map((q) => normalizeQuestionShape(q));
      inlineImages = data.images || {};
      imageFiles.clear();
      if (data.global_time_limit_sec && !document.getElementById('sess-global-min').value) {
        document.getElementById('sess-global-min').value = String(Math.round((data.global_time_limit_sec / 60) * 100) / 100);
      }
      render();
      showInfo(`Fichier « ${file.name} » chargé (${questions.length} question(s)).`);
    } catch (err) {
      showError(err.message);
    } finally {
      e.target.value = '';
    }
  });

  function validateClientSide() {
    if (questions.length === 0) {
      throw new Error('Ajoutez au moins une question.');
    }
    questions.forEach((q, idx) => {
      const num = idx + 1;
      if (!q.question.trim()) {
        throw new Error(`Question #${num} : l'intitulé ne peut pas être vide.`);
      }
      if (q.type === 'text') {
        const nonEmpty = q.correct.map((c) => c.trim()).filter(Boolean);
        if (nonEmpty.length === 0) {
          throw new Error(`Question #${num} : indiquez au moins une réponse texte attendue.`);
        }
      } else {
        if (q.options.some((o) => !o.trim())) {
          throw new Error(`Question #${num} : aucune proposition ne doit être vide.`);
        }
        if (q.correct.length === 0) {
          throw new Error(`Question #${num} : cochez au moins une bonne réponse.`);
        }
      }
    });
  }

  function buildExportFormData(action) {
    validateClientSide();

    const fd = new FormData();
    fd.append('csrf_token', window.EDITOR_CSRF);
    fd.append('action', action);
    fd.append('quiz_title', titleEl.value.trim());

    const payloadQuestions = questions.map((q) => ({
      type: q.type,
      question: q.question.trim(),
      options: q.type === 'text' ? [] : q.options.map((o) => o.trim()),
      correct: q.type === 'text' ? q.correct.map((c) => c.trim()).filter(Boolean) : q.correct,
      points: q.points.trim() || '1',
      image: q.image.trim(),
      time_limit: q.time_limit ? String(q.time_limit).trim() : ''
    }));
    fd.append('questions_json', JSON.stringify(payloadQuestions));

    // Joindre uniquement les images référencées
    const referenced = new Set(
      payloadQuestions.map((q) => q.image.toLowerCase()).filter(Boolean)
    );
    const inlineToSend = {};
    for (const [name, dataUrl] of Object.entries(inlineImages)) {
      if (referenced.has(name.toLowerCase())) {
        inlineToSend[name] = dataUrl;
      }
    }
    fd.append('inline_images_json', JSON.stringify(inlineToSend));

    for (const [key, file] of imageFiles.entries()) {
      if (referenced.has(key)) {
        fd.append('images[]', file, file.name);
      }
    }

    return fd;
  }

  async function triggerDownload(action, fallbackName) {
    clearMessages();
    try {
      const fd = buildExportFormData(action);
      const res = await fetch('/trainer/editor.php', { method: 'POST', body: fd });
      const contentType = res.headers.get('Content-Type') || '';

      if (!res.ok || contentType.includes('application/json')) {
        const errData = await res.json();
        throw new Error(errData.error || 'Erreur lors de la génération du fichier.');
      }

      const blob = await res.blob();
      const disp = res.headers.get('Content-Disposition') || '';
      const match = disp.match(/filename="([^"]+)"/i);
      const filename = match ? match[1] : fallbackName;

      const url = URL.createObjectURL(blob);
      const a = document.createElement('a');
      a.href = url;
      a.download = filename;
      document.body.appendChild(a);
      a.click();
      a.remove();
      setTimeout(() => URL.revokeObjectURL(url), 2000);
    } catch (err) {
      showError(err.message);
    }
  }

  document.getElementById('btn-download-csv').addEventListener('click', () => {
    triggerDownload('export_csv', 'questions.csv');
  });

  document.getElementById('btn-download-zip').addEventListener('click', () => {
    triggerDownload('export_zip', 'kit_qcm.zip');
  });

  document.getElementById('btn-create-session').addEventListener('click', async () => {
    clearMessages();
    const btn = document.getElementById('btn-create-session');
    try {
      const sessTitle = titleEl.value.trim();
      if (!sessTitle) {
        throw new Error('Veuillez renseigner le titre du questionnaire en haut de la page avant de créer la session.');
      }
      const fd = buildExportFormData('create_session');
      fd.append('title', sessTitle);
      fd.append('code', document.getElementById('sess-code').value.trim());
      fd.append('target_scale', document.getElementById('sess-scale').value.trim());
      fd.append('penalty_mode', document.getElementById('sess-penalty').value);
      fd.append('grace_ms', String(window.EDITOR_DEFAULT_GRACE_MS || 1000));
      fd.append('global_time_limit_min', document.getElementById('sess-global-min').value.trim());
      if (document.getElementById('sess-shuffle-q').checked) fd.append('shuffle_questions', '1');
      if (document.getElementById('sess-shuffle-o').checked) fd.append('shuffle_options', '1');

      btn.disabled = true;
      btn.textContent = 'Création en cours…';

      const res = await fetch('/trainer/editor.php', { method: 'POST', body: fd });
      const data = await res.json();
      if (!res.ok || !data.ok) {
        throw new Error(data.error || 'Impossible de créer la session.');
      }
      localStorage.removeItem(DRAFT_KEY);
      window.location.href = data.redirect;
    } catch (err) {
      showError(err.message);
      btn.disabled = false;
      btn.textContent = 'Créer la session et générer le QR code';
    }
  });

  // Initialisation
  if (!loadDraft()) {
    questions = [createEmptyQuestion('single')];
  }
  render();
})();
