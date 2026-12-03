/**
 * Capteur anti-triche (style PIX) et navigation mobile-first pour exam.php.
 * - Affiche 1 question par écran (identification exacte de la question active).
 * - Détecte visibilitychange (hidden/visible), window.blur/focus et pagehide.
 * - Envoie immédiatement via navigator.sendBeacon (avec repli fetch keepalive).
 * - Conserve les réponses en brouillon dans sessionStorage en cas de F5 accidentel.
 */
(function () {
  'use strict';

  var configEl = document.getElementById('exam-config');
  if (!configEl) {
    return;
  }

  var config;
  try {
    config = JSON.parse(configEl.textContent || '{}');
  } catch (err) {
    return;
  }

  var questionIds = Array.isArray(config.questionIds) ? config.questionIds : [];
  if (!questionIds.length) {
    return;
  }

  var studentKey = String(config.studentKey || '');
  var sessionCode = String(config.sessionCode || '');
  var penaltyMode = String(config.penaltyMode || 'question_zero');
  var graceMs = Number(config.graceMs || 1000);
  var logUrl = String(config.logUrl || '/api/log_event.php');
  var submitUrl = String(config.submitUrl || '/api/submit_exam.php');
  var draftStorageKey = 'eval_draft_' + sessionCode + '_' + studentKey;

  var currentIndex = 0;
  var isSubmitting = false;
  var isExamFinished = false;
  var isCurrentlyAway = false;
  var awayStartedAtMs = 0;
  var awayQuestionId = questionIds[0];
  var flaggedQuestionMap = {};

  if (Array.isArray(config.initialFlaggedQuestionIds)) {
    config.initialFlaggedQuestionIds.forEach(function (qid) {
      flaggedQuestionMap[String(qid)] = true;
    });
  }

  var cards = Array.prototype.slice.call(document.querySelectorAll('.question-card'));
  var dots = Array.prototype.slice.call(document.querySelectorAll('.q-dot'));
  var progressFill = document.getElementById('progress-fill');
  var progressText = document.getElementById('progress-text');
  var prevBtn = document.getElementById('btn-prev');
  var nextBtn = document.getElementById('btn-next');
  var submitBtn = document.getElementById('btn-submit');
  var alertBanner = document.getElementById('cheat-alert-banner');
  var submitErrorEl = document.getElementById('submit-error');
  var quizScreen = document.getElementById('quiz-screen');
  var confirmationScreen = document.getElementById('confirmation-screen');
  var confirmationTimeEl = document.getElementById('confirmation-time');
  var confirmationReasonEl = document.getElementById('confirmation-reason');
  var globalTimerBadge = document.getElementById('global-timer-badge');
  var imageLightbox = document.getElementById('image-lightbox');
  var imageLightboxImg = document.getElementById('image-lightbox-img');

  var globalTimeLimitSec = Number(config.globalTimeLimitSec || 0);
  var serverClockOffsetMs = Date.now() - Number(config.serverNowMs || Date.now());
  var startedAtClientMs = Number(config.startedAtMs || Date.now()) + serverClockOffsetMs;
  var globalDeadlineMs = globalTimeLimitSec > 0 ? startedAtClientMs + globalTimeLimitSec * 1000 : 0;
  var questionTimeLimits = (config.questionTimeLimits && typeof config.questionTimeLimits === 'object')
    ? config.questionTimeLimits
    : {};
  var questionRemainingMs = {};
  var expiredQuestions = {};
  var timerIntervalId = null;
  var lastTickMs = Date.now();

  questionIds.forEach(function (qid) {
    var sec = Number(questionTimeLimits[String(qid)] || 0);
    if (sec > 0) {
      questionRemainingMs[String(qid)] = sec * 1000;
    }
  });

  function getActiveQuestionId() {
    return questionIds[currentIndex] || questionIds[0];
  }

  function sendTelemetry(payload) {
    var body = JSON.stringify(payload);
    if (navigator.sendBeacon) {
      try {
        var blob = new Blob([body], { type: 'application/json' });
        if (navigator.sendBeacon(logUrl, blob)) {
          return;
        }
      } catch (e) {
        // Repli sur fetch keepalive ci-dessous
      }
    }
    try {
      fetch(logUrl, {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: body,
        keepalive: true,
        credentials: 'same-origin'
      }).catch(function () {});
    } catch (e) {
      // Silencieux pour ne pas bloquer l'élève hors ligne temporaire
    }
  }

  function showCheatBanner(durationMs) {
    if (!alertBanner || penaltyMode === 'none') {
      return;
    }
    var seconds = (durationMs / 1000).toFixed(1).replace('.', ',');
    if (penaltyMode === 'question_zero') {
      alertBanner.textContent =
        'Attention : sortie d\'écran détectée (' + seconds + ' s). Conformément aux consignes, cette question ne sera pas comptabilisée.';
    } else {
      alertBanner.textContent =
        'Information : une sortie d\'écran (' + seconds + ' s) a été enregistrée pour le bilan formateur.';
    }
    alertBanner.classList.remove('hidden');
  }

  function handleLeave(eventType) {
    if (isExamFinished || isSubmitting || isCurrentlyAway) {
      return;
    }
    isCurrentlyAway = true;
    awayStartedAtMs = Date.now();
    awayQuestionId = getActiveQuestionId();

    sendTelemetry({
      student_key: studentKey,
      session_code: sessionCode,
      question_id: awayQuestionId,
      event_type: eventType,
      phase: 'leave',
      client_ts_ms: awayStartedAtMs
    });
  }

  function handleReturn(eventType) {
    if (isExamFinished || isSubmitting || !isCurrentlyAway) {
      return;
    }
    // Ne pas considérer le retour effectif si l'onglet est encore masqué
    if (document.hidden) {
      return;
    }
    var nowMs = Date.now();
    var durationMs = Math.max(0, nowMs - awayStartedAtMs);
    var impactedQuestionId = awayQuestionId;
    isCurrentlyAway = false;

    sendTelemetry({
      student_key: studentKey,
      session_code: sessionCode,
      question_id: impactedQuestionId,
      event_type: eventType,
      phase: 'return',
      client_ts_ms: nowMs,
      duration_ms: durationMs
    });

    if (penaltyMode !== 'none' && durationMs >= graceMs) {
      flaggedQuestionMap[String(impactedQuestionId)] = true;
      updateDotsState();
      showCheatBanner(durationMs);
    }
  }

  // Capteurs anti-triche PIX-style
  document.addEventListener('visibilitychange', function () {
    if (document.hidden) {
      handleLeave('visibility_hidden');
    } else {
      handleReturn('visibility_visible');
    }
  });

  window.addEventListener('blur', function () {
    handleLeave('window_blur');
  });

  window.addEventListener('focus', function () {
    handleReturn('window_focus');
  });

  window.addEventListener('pagehide', function () {
    if (!isExamFinished && !isSubmitting && !isCurrentlyAway) {
      handleLeave('pagehide');
    }
  });

  // Anti-copier / coller dissuasif
  if (quizScreen) {
    ['copy', 'cut', 'contextmenu'].forEach(function (evtName) {
      quizScreen.addEventListener(evtName, function (evt) {
        evt.preventDefault();
      });
    });

    quizScreen.addEventListener('paste', function (evt) {
      var target = evt.target;
      if (target && (target.tagName === 'INPUT' || target.tagName === 'TEXTAREA')) {
        evt.preventDefault();
      }
    });
  }

  // Collecte et brouillon local des réponses
  function collectAnswers() {
    var answers = {};
    questionIds.forEach(function (qid) {
      var card = document.querySelector('.question-card[data-question-id="' + qid + '"]');
      if (!card) {
        return;
      }
      var qType = card.getAttribute('data-question-type');
      if (qType === 'single') {
        var checked = card.querySelector('input[type="radio"]:checked');
        answers[String(qid)] = checked ? checked.value : '';
      } else if (qType === 'multiple') {
        var checkedBoxes = card.querySelectorAll('input[type="checkbox"]:checked');
        var vals = [];
        checkedBoxes.forEach(function (box) {
          vals.push(box.value);
        });
        answers[String(qid)] = vals;
      } else {
        var textInput = card.querySelector('input[type="text"], textarea');
        answers[String(qid)] = textInput ? textInput.value : '';
      }
    });
    return answers;
  }

  function isQuestionAnswered(qid) {
    var answers = collectAnswers();
    var val = answers[String(qid)];
    if (Array.isArray(val)) {
      return val.length > 0;
    }
    return String(val || '').trim() !== '';
  }

  function saveDraft() {
    try {
      var payload = {
        index: currentIndex,
        answers: collectAnswers(),
        questionRemainingMs: questionRemainingMs,
        expiredQuestions: expiredQuestions
      };
      sessionStorage.setItem(draftStorageKey, JSON.stringify(payload));
    } catch (e) {
      // sessionStorage indisponible (navigation privée stricte)
    }
  }

  function restoreDraft() {
    try {
      var raw = sessionStorage.getItem(draftStorageKey);
      if (!raw) {
        return;
      }
      var draft = JSON.parse(raw);
      if (!draft || typeof draft !== 'object') {
        return;
      }
      var answers = draft.answers || {};
      questionIds.forEach(function (qid) {
        var card = document.querySelector('.question-card[data-question-id="' + qid + '"]');
        if (!card) {
          return;
        }
        var qType = card.getAttribute('data-question-type');
        var saved = answers[String(qid)];
        if (saved === undefined || saved === null) {
          return;
        }
        if (qType === 'single') {
          var radio = card.querySelector('input[type="radio"][value="' + CSS.escape(String(saved)) + '"]');
          if (radio) {
            radio.checked = true;
          }
        } else if (qType === 'multiple' && Array.isArray(saved)) {
          saved.forEach(function (v) {
            var cb = card.querySelector('input[type="checkbox"][value="' + CSS.escape(String(v)) + '"]');
            if (cb) {
              cb.checked = true;
            }
          });
        } else if (qType === 'text') {
          var txt = card.querySelector('input[type="text"], textarea');
          if (txt) {
            txt.value = String(saved);
          }
        }
      });

      if (draft.questionRemainingMs && typeof draft.questionRemainingMs === 'object') {
        Object.keys(questionRemainingMs).forEach(function (key) {
          if (typeof draft.questionRemainingMs[key] === 'number' && draft.questionRemainingMs[key] >= 0) {
            questionRemainingMs[key] = Math.min(questionRemainingMs[key], Number(questionTimeLimits[key] || 0) * 1000);
          }
        });
      }
      if (draft.expiredQuestions && typeof draft.expiredQuestions === 'object') {
        Object.keys(draft.expiredQuestions).forEach(function (key) {
          if (draft.expiredQuestions[key]) {
            expiredQuestions[key] = true;
            lockQuestionCard(key);
          }
        });
      }

      if (typeof draft.index === 'number' && draft.index >= 0 && draft.index < questionIds.length) {
        currentIndex = draft.index;
      }
    } catch (e) {
      // Ignorer brouillon corrompu
    }
  }

  function syncOptionStyles() {
    document.querySelectorAll('.option-item').forEach(function (label) {
      var input = label.querySelector('input');
      if (input && input.checked) {
        label.classList.add('is-selected');
      } else {
        label.classList.remove('is-selected');
      }
    });
  }

  function updateDotsState() {
    dots.forEach(function (dot, idx) {
      var qid = questionIds[idx];
      dot.classList.toggle('is-active', idx === currentIndex);
      dot.classList.toggle('is-answered', isQuestionAnswered(qid));
      dot.classList.toggle('is-flagged', penaltyMode !== 'none' && !!flaggedQuestionMap[String(qid)]);
      dot.classList.toggle('is-expired', !!expiredQuestions[String(qid)]);
    });
  }

  function formatTimer(totalSec) {
    var s = Math.max(0, Math.floor(totalSec));
    var hours = Math.floor(s / 3600);
    var mins = Math.floor((s % 3600) / 60);
    var secs = s % 60;
    var mm = (mins < 10 ? '0' : '') + mins;
    var ss = (secs < 10 ? '0' : '') + secs;
    if (hours > 0) {
      return hours + ':' + mm + ':' + ss;
    }
    return mm + ':' + ss;
  }

  function applyTimerBadgeState(el, remainingSec, totalSec) {
    if (!el) {
      return;
    }
    el.classList.remove('is-warning', 'is-danger');
    var dangerThreshold = totalSec && totalSec <= 30 ? Math.max(5, Math.floor(totalSec * 0.25)) : 15;
    var warningThreshold = totalSec && totalSec <= 60 ? Math.max(10, Math.floor(totalSec * 0.5)) : 60;
    if (remainingSec <= dangerThreshold) {
      el.classList.add('is-danger');
    } else if (remainingSec <= warningThreshold) {
      el.classList.add('is-warning');
    }
  }

  function lockQuestionCard(qid) {
    var card = document.querySelector('.question-card[data-question-id="' + qid + '"]');
    if (!card) {
      return;
    }
    card.classList.add('is-expired');
    card.querySelectorAll('input, textarea').forEach(function (el) {
      el.disabled = true;
    });
    var badge = card.querySelector('.question-timer-badge');
    if (badge) {
      badge.textContent = 'Temps écoulé';
      badge.classList.remove('is-warning');
      badge.classList.add('is-danger');
    }
  }

  function updateTimersUI() {
    if (globalTimerBadge && globalDeadlineMs > 0) {
      var gRemMs = Math.max(0, globalDeadlineMs - Date.now());
      var gRemSec = Math.max(0, Math.ceil(gRemMs / 1000));
      globalTimerBadge.textContent = '⏱ Global : ' + formatTimer(gRemSec) + ' / ' + formatTimer(globalTimeLimitSec);
      applyTimerBadgeState(globalTimerBadge, gRemSec, globalTimeLimitSec);
    }
    questionIds.forEach(function (qid) {
      var key = String(qid);
      var totalSec = Number(questionTimeLimits[key] || 0);
      if (totalSec > 0) {
        var badge = document.querySelector('.question-timer-badge[data-qid="' + qid + '"]');
        if (badge) {
          if (expiredQuestions[key]) {
            badge.textContent = 'Temps écoulé';
            badge.classList.remove('is-warning');
            badge.classList.add('is-danger');
          } else {
            var remMs = Math.max(0, questionRemainingMs[key] || 0);
            var qRemSec = Math.max(0, Math.ceil(remMs / 1000));
            badge.textContent = '⏱ ' + formatTimer(qRemSec) + ' / ' + formatTimer(totalSec);
            applyTimerBadgeState(badge, qRemSec, totalSec);
          }
        }
      }
    });
  }

  function findFirstNonExpiredIndex() {
    for (var i = 0; i < questionIds.length; i++) {
      if (!expiredQuestions[String(questionIds[i])]) {
        return i;
      }
    }
    return -1;
  }

  function areAllQuestionsExpired() {
    return questionIds.every(function (qid) {
      return !!expiredQuestions[String(qid)];
    });
  }

  function startTimers() {
    if (globalDeadlineMs <= 0 && Object.keys(questionTimeLimits).length === 0) {
      return;
    }
    lastTickMs = Date.now();
    updateTimersUI();
    timerIntervalId = window.setInterval(function () {
      if (isExamFinished || isSubmitting) {
        return;
      }
      var now = Date.now();
      var delta = Math.max(0, now - lastTickMs);
      lastTickMs = now;

      if (globalDeadlineMs > 0 && now >= globalDeadlineMs) {
        updateTimersUI();
        submitExam(true, 'Le temps global imparti est écoulé : votre copie a été enregistrée automatiquement.');
        return;
      }

      var activeQid = String(getActiveQuestionId());
      if (questionTimeLimits[activeQid] > 0 && !expiredQuestions[activeQid]) {
        questionRemainingMs[activeQid] = Math.max(0, (questionRemainingMs[activeQid] || 0) - delta);
        if (questionRemainingMs[activeQid] <= 0) {
          expiredQuestions[activeQid] = true;
          lockQuestionCard(activeQid);
          updateDotsState();
          saveDraft();

          if (areAllQuestionsExpired()) {
            updateTimersUI();
            submitExam(true, 'Le temps imparti pour les questions est écoulé : votre copie a été enregistrée automatiquement.');
            return;
          }
          if (currentIndex < questionIds.length - 1) {
            currentIndex++;
            renderStep();
            window.scrollTo({ top: 0, behavior: 'smooth' });
            return;
          }
          var nextOpenIdx = findFirstNonExpiredIndex();
          if (nextOpenIdx !== -1 && nextOpenIdx !== currentIndex) {
            currentIndex = nextOpenIdx;
            renderStep();
            window.scrollTo({ top: 0, behavior: 'smooth' });
            return;
          }
        }
      }

      updateTimersUI();
    }, 250);
  }

  function closeImageLightbox() {
    if (!imageLightbox) {
      return;
    }
    imageLightbox.classList.add('hidden');
    if (imageLightboxImg) {
      imageLightboxImg.src = '';
    }
  }

  function openImageLightbox(src, alt) {
    if (!imageLightbox || !imageLightboxImg) {
      return;
    }
    imageLightboxImg.src = src;
    imageLightboxImg.alt = alt || 'Illustration agrandie';
    imageLightbox.classList.remove('hidden');
  }

  document.querySelectorAll('.question-image-thumb').forEach(function (imgEl) {
    imgEl.addEventListener('click', function () {
      openImageLightbox(imgEl.src, imgEl.alt);
    });
  });

  if (imageLightbox) {
    imageLightbox.addEventListener('click', function () {
      closeImageLightbox();
    });
  }

  document.addEventListener('keydown', function (evt) {
    if (evt.key === 'Escape' && imageLightbox && !imageLightbox.classList.contains('hidden')) {
      closeImageLightbox();
    }
  });

  function renderStep() {
    cards.forEach(function (card, idx) {
      card.classList.toggle('is-active', idx === currentIndex);
    });

    var total = questionIds.length;
    var humanStep = currentIndex + 1;
    var pct = Math.round((humanStep / total) * 100);

    if (progressFill) {
      progressFill.style.width = pct + '%';
    }
    if (progressText) {
      progressText.textContent = 'Question ' + humanStep + ' / ' + total;
    }

    if (prevBtn) {
      prevBtn.disabled = currentIndex === 0;
    }
    if (nextBtn) {
      nextBtn.classList.toggle('hidden', currentIndex === total - 1);
    }
    if (submitBtn) {
      submitBtn.classList.toggle('hidden', currentIndex !== total - 1);
    }

    closeImageLightbox();
    syncOptionStyles();
    updateDotsState();
    updateTimersUI();
    saveDraft();
  }

  // Événements de navigation et saisie
  dots.forEach(function (dot, idx) {
    dot.addEventListener('click', function () {
      currentIndex = idx;
      renderStep();
      window.scrollTo({ top: 0, behavior: 'smooth' });
    });
  });

  if (prevBtn) {
    prevBtn.addEventListener('click', function () {
      if (currentIndex > 0) {
        currentIndex--;
        renderStep();
        window.scrollTo({ top: 0, behavior: 'smooth' });
      }
    });
  }

  if (nextBtn) {
    nextBtn.addEventListener('click', function () {
      if (currentIndex < questionIds.length - 1) {
        currentIndex++;
        renderStep();
        window.scrollTo({ top: 0, behavior: 'smooth' });
      }
    });
  }

  if (quizScreen) {
    quizScreen.addEventListener('change', function () {
      syncOptionStyles();
      updateDotsState();
      saveDraft();
    });
    quizScreen.addEventListener('input', function () {
      updateDotsState();
      saveDraft();
    });
  }

  // Soumission finale vers api/submit_exam.php
  function submitExam(skipConfirm, autoReason) {
    if (isSubmitting || isExamFinished) {
      return;
    }

    if (!skipConfirm) {
      var unansweredCount = 0;
      questionIds.forEach(function (qid) {
        if (!isQuestionAnswered(qid)) {
          unansweredCount++;
        }
      });

      var confirmMsg =
        unansweredCount > 0
          ? 'Il reste ' + unansweredCount + ' question(s) sans réponse. Voulez-vous vraiment envoyer votre copie définitive ?'
          : 'Confirmez-vous l\'envoi définitif de votre copie ?';

      if (!window.confirm(confirmMsg)) {
        return;
      }
    }

    isSubmitting = true;
    if (submitBtn) {
      submitBtn.disabled = true;
      submitBtn.textContent = 'Envoi en cours...';
    }
    if (submitErrorEl) {
      submitErrorEl.classList.add('hidden');
    }

    fetch(submitUrl, {
      method: 'POST',
      headers: { 'Content-Type': 'application/json' },
      credentials: 'same-origin',
      body: JSON.stringify({
        student_key: studentKey,
        session_code: sessionCode,
        answers: collectAnswers()
      })
    })
      .then(function (resp) {
        return resp.json().then(function (data) {
          return { ok: resp.ok, data: data };
        });
      })
      .then(function (res) {
        if (!res.ok || !res.data || !res.data.ok) {
          throw new Error((res.data && res.data.error) || 'Erreur lors de l\'enregistrement de la copie.');
        }
        isExamFinished = true;
        if (timerIntervalId) {
          window.clearInterval(timerIntervalId);
          timerIntervalId = null;
        }
        closeImageLightbox();
        try {
          sessionStorage.removeItem(draftStorageKey);
        } catch (e) {}

        if (quizScreen) {
          quizScreen.classList.add('hidden');
        }
        if (confirmationScreen) {
          confirmationScreen.classList.remove('hidden');
        }
        if (confirmationTimeEl && res.data.submitted_at) {
          confirmationTimeEl.textContent = res.data.submitted_at;
        }
        if (confirmationReasonEl && autoReason) {
          confirmationReasonEl.textContent = autoReason;
          confirmationReasonEl.classList.remove('hidden');
        }
        var topbar = document.getElementById('exam-topbar');
        if (topbar) {
          topbar.classList.add('hidden');
        }
      })
      .catch(function (err) {
        isSubmitting = false;
        if (submitBtn) {
          submitBtn.disabled = false;
          submitBtn.textContent = 'Envoyer ma copie';
        }
        if (submitErrorEl) {
          submitErrorEl.textContent = err.message || 'Impossible de contacter le serveur. Vérifiez votre connexion et réessayez.';
          submitErrorEl.classList.remove('hidden');
        }
      });
  }

  if (submitBtn) {
    submitBtn.addEventListener('click', function () {
      submitExam(false, '');
    });
  }

  // Initialisation
  restoreDraft();
  renderStep();
  startTimers();
})();
