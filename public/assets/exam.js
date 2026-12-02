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
        answers: collectAnswers()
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
    });
  }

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

    syncOptionStyles();
    updateDotsState();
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
  if (submitBtn) {
    submitBtn.addEventListener('click', function () {
      if (isSubmitting || isExamFinished) {
        return;
      }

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

      isSubmitting = true;
      submitBtn.disabled = true;
      submitBtn.textContent = 'Envoi en cours...';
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
          var topbar = document.getElementById('exam-topbar');
          if (topbar) {
            topbar.classList.add('hidden');
          }
        })
        .catch(function (err) {
          isSubmitting = false;
          submitBtn.disabled = false;
          submitBtn.textContent = 'Envoyer ma copie';
          if (submitErrorEl) {
            submitErrorEl.textContent = err.message || 'Impossible de contacter le serveur. Vérifiez votre connexion et réessayez.';
            submitErrorEl.classList.remove('hidden');
          }
        });
    });
  }

  // Initialisation
  restoreDraft();
  renderStep();
})();
