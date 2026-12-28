/**
 * WP Inactivity Logout Pro - Client-side Tracker
 *
 * Gestisce il conteggio di inattività, la sincronizzazione keepalive verso il server
 * durante l'attività reale, la riproduzione audio sbloccata su user gesture con suoni locali,
 * ripetizioni configurabili e loop con intervallo minimo di 5 minuti, avviso visivo sulla barra del titolo
 * (anche su iframe same-origin come WordPress Playground), 8 design popup/banner
 * Light/Dark (default auto), opacità sfondo configurabile e modalità opzionale senza redirect.
 *
 * @package WPInactivityLogoutPro
 * @version 1.1.7
 * @author  PeopleInside
 */

(function () {
  'use strict';

  const config = window.wpInactivityData || null;
  if (!config) {
    return;
  }

  const timeoutMs = Math.max(60000, parseInt(config.timeoutMs, 10) || 1800000);
  const warningMs = Math.max(0, parseInt(config.warningMs, 10) || 0);
  const enableWarning = (config.enableWarningModal !== false) && (warningMs > 0) && (warningMs < timeoutMs);
  const serverSyncIntervalMs = Math.max(15000, parseInt(config.serverSyncIntervalMs, 10) || 60000);
  const audioRepeatCount = Math.max(1, Math.min(10, parseInt(config.audioRepeatCount, 10) || 3));
  const audioSoundPreset = typeof config.audioSoundPreset === 'string' ? config.audioSoundPreset : 'soft_chime';
  const enableAudioLoop = config.enableAudioLoop !== false;
  const MIN_AUDIO_LOOP_MINUTES = 5;
  const audioLoopIntervalMinutes = Math.max(MIN_AUDIO_LOOP_MINUTES, Math.min(60, parseInt(config.audioLoopIntervalMinutes, 10) || MIN_AUDIO_LOOP_MINUTES));
  const audioLoopIntervalMs = audioLoopIntervalMinutes * 60 * 1000;
  const enableTitleAlert = config.enableTitleAlert !== false;
  const enableDesktopNotification = Boolean(config.enableDesktopNotification);
  const disableLogoutRedirect = Boolean(config.disableLogoutRedirect);

  const popupDesign = typeof config.popupDesign === 'string' ? config.popupDesign : 'classic_card';
  const popupColorMode = typeof config.popupColorMode === 'string' ? config.popupColorMode : 'auto';
  const popupLightTheme = typeof config.popupLightTheme === 'string' ? config.popupLightTheme : 'classic_blue';
  const popupDarkTheme = typeof config.popupDarkTheme === 'string' ? config.popupDarkTheme : 'dark_blue';
  const rawBackdropOpacity = parseInt(config.backdropOpacity, 10);
  const backdropOpacity = Number.isNaN(rawBackdropOpacity) ? 35 : Math.max(0, Math.min(90, rawBackdropOpacity));

  const RING_CIRCUMFERENCE = 326.73;

  let lastActivityTime = Date.now();
  let lastServerSyncTime = Date.now();
  let hasUnsyncedActivity = false;
  let keepAliveInFlight = false;
  let isLoggingOut = false;
  let isSessionExpiredState = false;

  let warningTimer = null;
  let logoutTimer = null;
  let backgroundCheckInterval = null;
  let countdownInterval = null;
  let throttleResetTimeout = null;
  let isModalVisible = false;

  let lastMouseX = null;
  let lastMouseY = null;

  // Audio state (pre-unlocked on first user gesture to bypass browser autoplay restrictions)
  let sharedAudioCtx = null;
  let audioLoopInterval = null;
  let audioLoopTimeout = null;
  let lastAudioCycleEndTime = 0;
  let activeDesktopNotification = null;

  // Title alert state (supports nested same-origin iframes such as WordPress Playground)
  let originalTitleDocs = [];
  let titleAlertInterval = null;
  let titleAlertToggle = false;
  let currentFormattedRemaining = '';

  let broadcastChannel = null;
  if (config.enableMultiTabSync && typeof window.BroadcastChannel !== 'undefined') {
    try {
      broadcastChannel = new BroadcastChannel('wpinact_channel');
      broadcastChannel.onmessage = function (event) {
        if (!event.data) return;
        if (event.data.type === 'USER_ACTIVE') {
          if (!isSessionExpiredState) {
            handleRemoteActivity(event.data.timestamp);
          }
        } else if (event.data.type === 'LOGOUT_NOW') {
          performLogout(true, event.data.reason);
        }
      };
    } catch (e) {
      // Fallback via localStorage
    }
  }

  window.addEventListener('storage', function (e) {
    if (e.key === 'wpinact_last_activity' && e.newValue) {
      if (isSessionExpiredState) return;
      const remoteTime = parseInt(e.newValue, 10);
      if (remoteTime && remoteTime > lastActivityTime) {
        handleRemoteActivity(remoteTime);
      }
    } else if (e.key === 'wpinact_logout_trigger' && e.newValue) {
      performLogout(true);
    }
  });

  function getStoredRemoteActivity() {
    try {
      return parseInt(localStorage.getItem('wpinact_last_activity'), 10) || 0;
    } catch (e) {
      return 0;
    }
  }

  function storeLocalActivity(ts) {
    try {
      localStorage.setItem('wpinact_last_activity', String(ts));
    } catch (e) {}
  }

  function unlockAudioContext() {
    if (!config.enableAudioAlert || isSessionExpiredState) return;
    const AudioContextClass = window.AudioContext || window.webkitAudioContext;
    if (!AudioContextClass) return;

    try {
      if (!sharedAudioCtx) {
        sharedAudioCtx = new AudioContextClass();
      }
      if (sharedAudioCtx.state === 'suspended') {
        sharedAudioCtx.resume().catch(function () {});
      }
    } catch (e) {}
  }

  function maybeRequestNotificationPermission() {
    if (!enableDesktopNotification || typeof window.Notification === 'undefined') return;
    try {
      if (Notification.permission === 'default') {
        Notification.requestPermission().catch(function () {});
      }
    } catch (e) {}
  }

  function showDesktopNotification() {
    if (!enableDesktopNotification || typeof window.Notification === 'undefined') return;
    try {
      if (Notification.permission !== 'granted') return;
      closeDesktopNotification();
      const strings = config.strings || {};
      const title = strings.modalTitle || 'Session Expiring';
      const body = strings.modalMessage || '';
      activeDesktopNotification = new Notification(title, {
        body: body,
        tag: 'wpinact-session-warning',
        requireInteraction: true,
      });
      activeDesktopNotification.onclick = function () {
        try {
          window.focus();
        } catch (e) {}
        closeDesktopNotification();
      };
    } catch (e) {}
  }

  function closeDesktopNotification() {
    if (activeDesktopNotification) {
      try {
        activeDesktopNotification.close();
      } catch (e) {}
      activeDesktopNotification = null;
    }
  }

  function playTone(ctx, freqStart, freqEnd, startOffset, duration, type, peakGain) {
    const now = ctx.currentTime + startOffset;
    const osc = ctx.createOscillator();
    const gain = ctx.createGain();

    osc.type = type || 'sine';
    osc.frequency.setValueAtTime(freqStart, now);
    if (freqEnd && freqEnd !== freqStart) {
      osc.frequency.exponentialRampToValueAtTime(freqEnd, now + duration);
    }

    gain.gain.setValueAtTime(0.0001, now);
    gain.gain.linearRampToValueAtTime(peakGain || 0.07, now + 0.03);
    gain.gain.exponentialRampToValueAtTime(0.0001, now + duration);

    osc.connect(gain);
    gain.connect(ctx.destination);

    osc.start(now);
    osc.stop(now + duration + 0.02);
  }

  function playPresetChime(preset) {
    if (!config.enableAudioAlert) return;
    const AudioContextClass = window.AudioContext || window.webkitAudioContext;
    if (!AudioContextClass) return;

    try {
      if (!sharedAudioCtx) {
        sharedAudioCtx = new AudioContextClass();
      }
      const ctx = sharedAudioCtx;
      if (ctx.state === 'suspended') {
        ctx.resume().catch(function () {});
      }

      switch (preset) {
        case 'warm_bell':
          playTone(ctx, 440.0, 440.0, 0.0, 0.55, 'sine', 0.07);
          playTone(ctx, 659.25, 659.25, 0.04, 0.50, 'sine', 0.035);
          break;
        case 'gentle_marimba':
          playTone(ctx, 392.0, 392.0, 0.0, 0.22, 'triangle', 0.07);
          playTone(ctx, 587.33, 587.33, 0.18, 0.30, 'sine', 0.06);
          break;
        case 'calm_droplet':
          playTone(ctx, 698.46, 523.25, 0.0, 0.32, 'sine', 0.065);
          playTone(ctx, 523.25, 523.25, 0.22, 0.28, 'sine', 0.04);
          break;
        case 'classic_chime':
          playTone(ctx, 587.33, 587.33, 0.0, 0.16, 'sine', 0.07);
          playTone(ctx, 880.0, 880.0, 0.15, 0.32, 'sine', 0.07);
          break;
        case 'soft_chime':
        default:
          playTone(ctx, 523.25, 523.25, 0.0, 0.24, 'sine', 0.06);
          playTone(ctx, 659.25, 659.25, 0.14, 0.28, 'sine', 0.055);
          playTone(ctx, 783.99, 783.99, 0.28, 0.36, 'sine', 0.045);
          break;
      }
    } catch (e) {
      // Ignora errori AudioContext se bloccato dalle policy del browser
    }
  }

  function stopAudioAlertSequence() {
    if (audioLoopInterval) {
      clearInterval(audioLoopInterval);
      audioLoopInterval = null;
    }
    if (audioLoopTimeout) {
      clearTimeout(audioLoopTimeout);
      audioLoopTimeout = null;
    }
  }

  function scheduleNextAudioLoop() {
    if (!enableAudioLoop || !isModalVisible || isLoggingOut || isSessionExpiredState) {
      return;
    }
    if (audioLoopTimeout) {
      clearTimeout(audioLoopTimeout);
      audioLoopTimeout = null;
    }
    const now = Date.now();
    const elapsedSinceLastCycle = lastAudioCycleEndTime > 0 ? (now - lastAudioCycleEndTime) : 0;
    const waitMs = Math.max(audioLoopIntervalMs, audioLoopIntervalMs - elapsedSinceLastCycle);
    audioLoopTimeout = setTimeout(function () {
      audioLoopTimeout = null;
      if (!isModalVisible || isLoggingOut || isSessionExpiredState) {
        stopAudioAlertSequence();
        return;
      }
      // Sicurezza extra per schede in background: garantisce sempre almeno 5 minuti reali tra un ciclo e l'altro.
      if (lastAudioCycleEndTime > 0 && (Date.now() - lastAudioCycleEndTime) < (MIN_AUDIO_LOOP_MINUTES * 60 * 1000)) {
        scheduleNextAudioLoop();
        return;
      }
      playAudioBurst();
    }, waitMs);
  }

  function playAudioBurst() {
    if (audioLoopInterval) {
      clearInterval(audioLoopInterval);
      audioLoopInterval = null;
    }
    if (!config.enableAudioAlert || !isModalVisible || isLoggingOut || isSessionExpiredState) {
      return;
    }

    const repeatDelayMs = 2400;
    let beatIndex = 0;

    // Primo suono immediato (beat 0)
    playPresetChime(audioSoundPreset);

    if (audioRepeatCount <= 1) {
      lastAudioCycleEndTime = Date.now();
      scheduleNextAudioLoop();
      return;
    }

    audioLoopInterval = setInterval(function () {
      if (!isModalVisible || isLoggingOut || isSessionExpiredState) {
        stopAudioAlertSequence();
        return;
      }

      beatIndex += 1;

      if (beatIndex < audioRepeatCount) {
        playPresetChime(audioSoundPreset);
      } else {
        clearInterval(audioLoopInterval);
        audioLoopInterval = null;
        lastAudioCycleEndTime = Date.now();
        scheduleNextAudioLoop();
      }
    }, repeatDelayMs);
  }

  function startAudioAlertSequence() {
    stopAudioAlertSequence();
    if (!config.enableAudioAlert) return;
    lastAudioCycleEndTime = 0;
    playAudioBurst();
  }

  function getAccessibleTitleDocuments() {
    const docs = [];
    const seen = [];
    let win = window;

    while (win && seen.indexOf(win) === -1) {
      seen.push(win);
      try {
        if (win.document && typeof win.document.title === 'string') {
          docs.push(win.document);
        }
      } catch (e) {
        // Cross-origin frame: interrompi la risalita in sicurezza
        break;
      }
      try {
        if (!win.parent || win.parent === win) {
          break;
        }
        win = win.parent;
      } catch (e) {
        break;
      }
    }

    return docs;
  }

  // Marcatori del titolo lampeggiante: servono a riconoscere un titolo "di avviso"
  // anche se lo stato in memoria si è perso (es. più istanze dello script in iframe annidati).
  const TITLE_ALERT_PREFIX = '\u26A0\uFE0F ';
  const TITLE_STORE_ATTR = 'data-wpinact-original-title';

  function getTitleAlertLabel() {
    return (config.strings && config.strings.tabAlertTitle)
      ? config.strings.tabAlertTitle
      : 'Session Expiring!';
  }

  function isAlertTitle(title) {
    if (typeof title !== 'string' || title.indexOf(TITLE_ALERT_PREFIX) !== 0) return false;
    const label = getTitleAlertLabel();
    return title.length >= label.length && title.slice(-label.length) === label;
  }

  // Ricava il titolo originale partendo da un titolo di avviso (fallback estremo).
  function stripAlertFromTitle(title) {
    let t = title.slice(TITLE_ALERT_PREFIX.length);
    t = t.replace(/^\[\d+:\d{2}\]\s/, '');
    const label = getTitleAlertLabel();
    if (t.slice(-label.length) === label) {
      t = t.slice(0, t.length - label.length);
    }
    return t;
  }

  function readStoredTitle(doc) {
    try {
      const v = doc.documentElement.getAttribute(TITLE_STORE_ATTR);
      return v === null ? null : v;
    } catch (e) {
      return null;
    }
  }

  function writeStoredTitle(doc, title) {
    try {
      doc.documentElement.setAttribute(TITLE_STORE_ATTR, title);
    } catch (e) {}
  }

  function clearStoredTitle(doc) {
    try {
      doc.documentElement.removeAttribute(TITLE_STORE_ATTR);
    } catch (e) {}
  }

  // Titolo "vero" del documento: non è mai quello lampeggiante, anche se un'altra
  // istanza dello script lo sta già modificando.
  function captureOriginalTitle(doc) {
    const current = doc.title || '';
    const stored = readStoredTitle(doc);
    if (isAlertTitle(current)) {
      return stored !== null ? stored : stripAlertFromTitle(current);
    }
    writeStoredTitle(doc, current);
    return current;
  }

  function startTitleAlert() {
    if (!enableTitleAlert) return;
    stopTitleAlert();

    const docs = getAccessibleTitleDocuments();
    originalTitleDocs = docs.map(function (doc) {
      return { doc: doc, title: captureOriginalTitle(doc) };
    });
    titleAlertToggle = false;

    const alertLabel = getTitleAlertLabel();

    function tickTitle() {
      if (!isModalVisible || isSessionExpiredState) {
        stopTitleAlert();
        return;
      }
      titleAlertToggle = !titleAlertToggle;
      const timePart = currentFormattedRemaining ? ('[' + currentFormattedRemaining + '] ') : '';
      const flashTitle = TITLE_ALERT_PREFIX + timePart + alertLabel;

      originalTitleDocs.forEach(function (entry) {
        try {
          const current = entry.doc.title || '';
          // Se la pagina ha cambiato titolo nel frattempo, quello è il nuovo originale.
          if (!isAlertTitle(current) && current !== entry.title) {
            entry.title = current;
            writeStoredTitle(entry.doc, current);
          }
          entry.doc.title = titleAlertToggle ? flashTitle : entry.title;
        } catch (e) {}
      });
    }

    tickTitle();
    titleAlertInterval = setInterval(tickTitle, 1000);
  }

  function stopTitleAlert() {
    if (titleAlertInterval) {
      clearInterval(titleAlertInterval);
      titleAlertInterval = null;
    }

    const restored = [];
    originalTitleDocs.forEach(function (entry) {
      try {
        if (entry.title !== undefined) {
          entry.doc.title = entry.title;
        }
        restored.push(entry.doc);
        clearStoredTitle(entry.doc);
      } catch (e) {}
    });
    originalTitleDocs = [];

    // Rete di sicurezza: se un documento accessibile mostra ancora il titolo di avviso
    // (stato perso o altra istanza), ripristina il titolo originale salvato.
    getAccessibleTitleDocuments().forEach(function (doc) {
      try {
        if (restored.indexOf(doc) !== -1) return;
        const current = doc.title || '';
        if (isAlertTitle(current)) {
          const stored = readStoredTitle(doc);
          doc.title = stored !== null ? stored : stripAlertFromTitle(current);
          clearStoredTitle(doc);
        }
      } catch (e) {}
    });
  }

  function resolveEffectiveColorMode() {
    if (popupColorMode === 'dark') return 'dark';
    if (popupColorMode === 'light') return 'light';
    if (window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches) {
      return 'dark';
    }
    return 'light';
  }

  function applyThemeClasses(overlay) {
    if (!overlay) return;
    const mode = resolveEffectiveColorMode();
    const theme = mode === 'dark' ? popupDarkTheme : popupLightTheme;

    const visibilityClass = overlay.classList.contains('wpinact-visible') ? 'wpinact-visible' : 'wpinact-hidden';
    const stateClass = isSessionExpiredState ? 'wpinact-state-loggedout' : 'wpinact-state-warning';
    const attentionClass = (!isSessionExpiredState && enableTitleAlert) ? 'wpinact-attention-active' : '';

    overlay.className =
      'wpinact-overlay ' +
      visibilityClass + ' ' +
      stateClass + ' ' +
      (attentionClass ? attentionClass + ' ' : '') +
      'wpinact-design-' + popupDesign + ' ' +
      'wpinact-mode-' + mode + ' ' +
      'wpinact-theme-' + theme;

    const opacityRatio = (backdropOpacity / 100).toFixed(2);
    overlay.style.setProperty('--wpinact-backdrop-opacity', opacityRatio);
    if (backdropOpacity === 0) {
      overlay.style.setProperty('--wpinact-backdrop-blur', '0px');
    } else {
      overlay.style.removeProperty('--wpinact-backdrop-blur');
    }
  }

  if (popupColorMode === 'auto' && window.matchMedia) {
    try {
      const mql = window.matchMedia('(prefers-color-scheme: dark)');
      const onSchemeChange = function () {
        const overlay = document.getElementById('wpinact-modal-overlay');
        if (overlay) {
          applyThemeClasses(overlay);
        }
      };
      if (typeof mql.addEventListener === 'function') {
        mql.addEventListener('change', onSchemeChange);
      } else if (typeof mql.addListener === 'function') {
        mql.addListener(onSchemeChange);
      }
    } catch (e) {}
  }

  function getDesignIconSvg(design, isExpired) {
    if (isExpired) {
      return (
        '<svg viewBox="0 0 24 24" width="26" height="26" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round">' +
          '<rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>' +
          '<path d="M7 11V7a5 5 0 0 1 10 0v4"></path>' +
        '</svg>'
      );
    }

    switch (design) {
      case 'modern_banner':
        return (
          '<svg viewBox="0 0 24 24" width="24" height="24" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round">' +
            '<path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path>' +
            '<path d="M13.73 21a2 2 0 0 1-3.46 0"></path>' +
          '</svg>'
        );
      case 'minimal_clean':
        return (
          '<svg viewBox="0 0 24 24" width="22" height="22" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round">' +
            '<circle cx="12" cy="12" r="9"></circle>' +
            '<line x1="12" y1="8" x2="12" y2="12"></line>' +
            '<line x1="12" y1="16" x2="12.01" y2="16"></line>' +
          '</svg>'
        );
      case 'radial_ring':
        return (
          '<svg viewBox="0 0 24 24" width="24" height="24" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round">' +
            '<path d="M12 22s8-4 8-10V5l-8-3-8 3v7c0 6 8 10 8 10z"></path>' +
            '<polyline points="12 8 12 12 15 14"></polyline>' +
          '</svg>'
        );
      case 'split_hero':
        return (
          '<svg viewBox="0 0 24 24" width="28" height="28" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round">' +
            '<path d="M5 22h14"></path>' +
            '<path d="M5 2h14"></path>' +
            '<path d="M17 22v-4.172a2 2 0 0 0-.586-1.414L12 12l-4.414 4.414A2 2 0 0 0 7 17.828V22"></path>' +
            '<path d="M7 2v4.172a2 2 0 0 0 .586 1.414L12 12l4.414-4.414A2 2 0 0 0 17 6.172V2"></path>' +
          '</svg>'
        );
      case 'digital_blocks':
        return (
          '<svg viewBox="0 0 24 24" width="22" height="22" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round">' +
            '<path d="M10.29 3.86L1.82 18a2 2 0 0 0 1.71 3h16.94a2 2 0 0 0 1.71-3L13.71 3.86a2 2 0 0 0-3.42 0z"></path>' +
            '<line x1="12" y1="9" x2="12" y2="13"></line>' +
            '<line x1="12" y1="17" x2="12.01" y2="17"></line>' +
          '</svg>'
        );
      case 'floating_glass':
        return (
          '<svg viewBox="0 0 24 24" width="26" height="26" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round">' +
            '<rect x="3" y="11" width="18" height="11" rx="2" ry="2"></rect>' +
            '<path d="M7 11V7a5 5 0 0 1 9.9-1"></path>' +
          '</svg>'
        );
      case 'bottom_bar':
        return (
          '<svg viewBox="0 0 24 24" width="20" height="20" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round">' +
            '<circle cx="12" cy="12" r="10"></circle>' +
            '<polyline points="12 6 12 12 16 14"></polyline>' +
          '</svg>'
        );
      case 'classic_card':
      default:
        return (
          '<svg viewBox="0 0 24 24" width="26" height="26" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round">' +
            '<circle cx="12" cy="12" r="10"></circle>' +
            '<polyline points="12 6 12 12 16 14"></polyline>' +
          '</svg>'
        );
    }
  }

  function createModalDOM() {
    const existing = document.getElementById('wpinact-modal-overlay');
    if (existing) {
      applyThemeClasses(existing);
      return existing;
    }

    const overlay = document.createElement('div');
    overlay.id = 'wpinact-modal-overlay';
    overlay.className = 'wpinact-overlay wpinact-hidden';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', popupDesign === 'bottom_bar' ? 'false' : 'true');
    overlay.setAttribute('aria-labelledby', 'wpinact-modal-title');

    overlay.innerHTML =
      '<div class="wpinact-modal-box">' +
        '<div class="wpinact-modal-header">' +
          '<div id="wpinact-modal-icon" class="wpinact-modal-icon">' +
            getDesignIconSvg(popupDesign, false) +
          '</div>' +
          '<div class="wpinact-header-text">' +
            '<h2 id="wpinact-modal-title" class="wpinact-title"></h2>' +
          '</div>' +
        '</div>' +
        '<div class="wpinact-modal-body">' +
          '<p id="wpinact-modal-message" class="wpinact-message"></p>' +
          '<div class="wpinact-countdown-container">' +
            '<span id="wpinact-countdown-label" class="wpinact-countdown-label"></span>' +
            '<div class="wpinact-ring-wrapper" aria-hidden="true">' +
              '<svg class="wpinact-ring-svg" viewBox="0 0 120 120">' +
                '<circle class="wpinact-ring-bg" cx="60" cy="60" r="52"></circle>' +
                '<circle id="wpinact-ring-progress" class="wpinact-ring-fg" cx="60" cy="60" r="52"></circle>' +
              '</svg>' +
              '<div id="wpinact-ring-timer" class="wpinact-ring-timer">--:--</div>' +
            '</div>' +
            '<div class="wpinact-digital-blocks" aria-hidden="true">' +
              '<span id="wpinact-digit-min" class="wpinact-digit-cell">--</span>' +
              '<span class="wpinact-digit-sep">:</span>' +
              '<span id="wpinact-digit-sec" class="wpinact-digit-cell">--</span>' +
            '</div>' +
            '<div id="wpinact-countdown-timer" class="wpinact-timer-display">--:--</div>' +
            '<div class="wpinact-progress-track">' +
              '<div id="wpinact-progress-bar" class="wpinact-progress-fill"></div>' +
            '</div>' +
          '</div>' +
        '</div>' +
        '<div class="wpinact-modal-footer">' +
          '<button type="button" id="wpinact-btn-logout" class="wpinact-btn wpinact-btn-secondary"></button>' +
          '<button type="button" id="wpinact-btn-stay" class="wpinact-btn wpinact-btn-primary"></button>' +
        '</div>' +
      '</div>';

    document.body.appendChild(overlay);
    applyThemeClasses(overlay);

    const strings = config.strings || {};
    document.getElementById('wpinact-modal-title').textContent = strings.modalTitle || '';
    document.getElementById('wpinact-modal-message').textContent = strings.modalMessage || '';
    document.getElementById('wpinact-countdown-label').textContent = strings.countdownLabel || '';
    document.getElementById('wpinact-btn-logout').textContent = strings.btnLogoutNow || '';
    document.getElementById('wpinact-btn-stay').textContent = strings.btnStayLogin || '';

    document.getElementById('wpinact-btn-stay').addEventListener('click', function () {
      if (isSessionExpiredState) {
        window.location.href = resolveSafeLoginUrl(config.loginAgainUrl || lastKnownRedirectUrl);
      } else {
        onStayLoggedIn();
      }
    });

    document.getElementById('wpinact-btn-logout').addEventListener('click', function () {
      if (isSessionExpiredState) {
        dismissLoggedOutModal();
      } else {
        onLogoutClick();
      }
    });

    return overlay;
  }

  let lastKnownRedirectUrl = config.loginRedirectUrl || config.logoutUrl || '';

  function resolveSafeLoginUrl(candidateUrl) {
    if (typeof candidateUrl === 'string' && candidateUrl.length > 0) {
      try {
        const parsed = new URL(candidateUrl, window.location.origin);
        if (parsed.origin === window.location.origin && (parsed.protocol === 'http:' || parsed.protocol === 'https:')) {
          return parsed.href;
        }
      } catch (e) {}
    }
    return config.loginRedirectUrl || config.logoutUrl || '/wp-login.php';
  }

  function showWarningModal() {
    if (isModalVisible || !enableWarning || isLoggingOut || isSessionExpiredState) return;
    // Allinea il server all'ultima attività reale prima del conto alla rovescia (evita scadenze server anticipate).
    if (hasUnsyncedActivity) {
      sendKeepAliveToServer(true);
    }
    isModalVisible = true;

    const overlay = createModalDOM();
    const iconEl = document.getElementById('wpinact-modal-icon');
    if (iconEl) {
      iconEl.innerHTML = getDesignIconSvg(popupDesign, false);
    }

    const strings = config.strings || {};
    document.getElementById('wpinact-modal-title').textContent = strings.modalTitle || '';
    document.getElementById('wpinact-modal-message').textContent = strings.modalMessage || '';
    document.getElementById('wpinact-countdown-label').textContent = strings.countdownLabel || '';
    document.getElementById('wpinact-btn-logout').textContent = strings.btnLogoutNow || '';
    document.getElementById('wpinact-btn-stay').textContent = strings.btnStayLogin || '';

    applyThemeClasses(overlay);
    overlay.classList.remove('wpinact-hidden');
    overlay.classList.add('wpinact-visible');

    const timerDisplay = document.getElementById('wpinact-countdown-timer');
    const ringTimer = document.getElementById('wpinact-ring-timer');
    const ringProgress = document.getElementById('wpinact-ring-progress');
    const digitMin = document.getElementById('wpinact-digit-min');
    const digitSec = document.getElementById('wpinact-digit-sec');
    const progressBar = document.getElementById('wpinact-progress-bar');
    const totalCountdownWindow = Math.max(1000, timeoutMs - warningMs);
    const deadline = lastActivityTime + timeoutMs;

    function updateCountdown() {
      const now = Date.now();
      const remainingMs = Math.max(0, deadline - now);
      const totalSec = Math.ceil(remainingMs / 1000);
      const minutes = Math.floor(totalSec / 60);
      const seconds = totalSec % 60;
      const minStr = (minutes < 10 ? '0' : '') + minutes;
      const secStr = (seconds < 10 ? '0' : '') + seconds;
      const formatted = minStr + ':' + secStr;

      currentFormattedRemaining = formatted;

      if (timerDisplay) {
        timerDisplay.textContent = formatted;
      }
      if (ringTimer) {
        ringTimer.textContent = formatted;
      }
      if (digitMin) {
        digitMin.textContent = minStr;
      }
      if (digitSec) {
        digitSec.textContent = secStr;
      }

      const ratio = Math.max(0, Math.min(1, remainingMs / totalCountdownWindow));
      if (progressBar) {
        progressBar.style.width = (ratio * 100) + '%';
      }
      if (ringProgress) {
        ringProgress.style.strokeDashoffset = String(RING_CIRCUMFERENCE * (1 - ratio));
      }

      if (remainingMs <= 0) {
        clearInterval(countdownInterval);
        countdownInterval = null;
        performLogout(false);
      }
    }

    updateCountdown();
    countdownInterval = setInterval(updateCountdown, 1000);

    startTitleAlert();
    startAudioAlertSequence();
    showDesktopNotification();

    if (popupDesign !== 'bottom_bar') {
      const stayBtn = document.getElementById('wpinact-btn-stay');
      if (stayBtn) {
        try {
          stayBtn.focus({ preventScroll: true });
        } catch (e) {}
      }
    }
  }

  function showLoggedOutModal(status, redirectUrl) {
    isSessionExpiredState = true;
    isLoggingOut = true;
    isModalVisible = true;
    currentFormattedRemaining = '';

    if (redirectUrl) {
      lastKnownRedirectUrl = redirectUrl;
    }

    stopAudioAlertSequence();
    stopTitleAlert();
    closeDesktopNotification();
    if (warningTimer) clearTimeout(warningTimer);
    if (logoutTimer) clearTimeout(logoutTimer);
    if (countdownInterval) clearInterval(countdownInterval);
    if (backgroundCheckInterval) clearInterval(backgroundCheckInterval);

    const overlay = createModalDOM();
    const iconEl = document.getElementById('wpinact-modal-icon');
    if (iconEl) {
      iconEl.innerHTML = getDesignIconSvg(popupDesign, true);
    }

    const strings = config.strings || {};
    let noticeText = strings.loggedoutNotice || '';
    if (status === 'closed_tab_expired') {
      noticeText = strings.closedTabNotice || strings.loggedoutNotice || '';
    } else if (status === 'manual_logout') {
      noticeText = strings.loggedoutManualNotice || strings.loggedoutNotice || '';
    }

    document.getElementById('wpinact-modal-title').textContent = strings.loggedoutPopupTitle || 'Session Expired';
    document.getElementById('wpinact-modal-message').textContent = noticeText;
    document.getElementById('wpinact-btn-logout').textContent = strings.btnClosePopup || 'Close';
    document.getElementById('wpinact-btn-stay').textContent = strings.btnLoginAgain || 'Log In Again';

    applyThemeClasses(overlay);
    overlay.classList.remove('wpinact-hidden');
    overlay.classList.add('wpinact-visible');

    const loginBtn = document.getElementById('wpinact-btn-stay');
    if (loginBtn && popupDesign !== 'bottom_bar') {
      try {
        loginBtn.focus({ preventScroll: true });
      } catch (e) {}
    }
  }

  function dismissLoggedOutModal() {
    isModalVisible = false;
    const overlay = document.getElementById('wpinact-modal-overlay');
    if (overlay) {
      overlay.classList.remove('wpinact-visible');
      overlay.classList.add('wpinact-hidden');
    }
  }

  function hideWarningModal() {
    // Il titolo va sempre ripristinato, anche se il modal risulta già chiuso.
    stopTitleAlert();
    if (!isModalVisible || isSessionExpiredState) return;
    isModalVisible = false;
    currentFormattedRemaining = '';

    stopAudioAlertSequence();
    closeDesktopNotification();

    if (countdownInterval) {
      clearInterval(countdownInterval);
      countdownInterval = null;
    }

    const overlay = document.getElementById('wpinact-modal-overlay');
    if (overlay) {
      overlay.classList.remove('wpinact-visible');
      overlay.classList.add('wpinact-hidden');
    }
  }

  function sendKeepAliveToServer(forceSync, reason) {
    if (isLoggingOut || isSessionExpiredState || keepAliveInFlight) return;
    if (!forceSync && !hasUnsyncedActivity) return;

    keepAliveInFlight = true;
    const formData = new FormData();
    formData.append('action', 'wpinact_keepalive');
    formData.append('nonce', config.nonce);
    formData.append('return_url', window.location.href);
    if (typeof reason === 'string' && reason.length > 0) {
      formData.append('reason', reason);
    }

    fetch(config.ajaxUrl, {
      method: 'POST',
      body: formData,
      credentials: 'same-origin',
    })
      .then(function (response) {
        return response.json().then(function (payload) {
          return { status: response.status, payload: payload };
        }).catch(function () {
          return { status: response.status, payload: null };
        });
      })
      .then(function (result) {
        keepAliveInFlight = false;
        if (result.status === 401 && result.payload && result.payload.data && result.payload.data.code === 'session_timeout_closed_tab') {
          isLoggingOut = true;
          stopAudioAlertSequence();
          stopTitleAlert();
          closeDesktopNotification();
          const data = result.payload.data;
          const targetRedirect = data.redirect || config.loginRedirectUrl || config.logoutUrl;
          if (disableLogoutRedirect || data.no_redirect) {
            showLoggedOutModal('closed_tab_expired', targetRedirect);
          } else {
            window.location.href = targetRedirect;
          }
          return;
        }
        if (result.payload && result.payload.success) {
          hasUnsyncedActivity = false;
          lastServerSyncTime = Date.now();
          if (result.payload.data && result.payload.data.nonce) {
            config.nonce = result.payload.data.nonce;
          }
        }
      })
      .catch(function (err) {
        keepAliveInFlight = false;
        console.warn('[WPInactivityLogout] Keepalive error:', err);
      });
  }

  function onStayLoggedIn() {
    hideWarningModal();
    stopTitleAlert();
    hasUnsyncedActivity = true;
    resetTimers(true);
    sendKeepAliveToServer(true, 'stay_logged_in');

    if (broadcastChannel) {
      broadcastChannel.postMessage({ type: 'USER_ACTIVE', timestamp: Date.now() });
    }
  }

  function onLogoutClick() {
    if (broadcastChannel) {
      broadcastChannel.postMessage({ type: 'LOGOUT_NOW', reason: 'manual_button' });
    }
    try {
      localStorage.setItem('wpinact_logout_trigger', String(Date.now()));
    } catch (e) {}
    performLogout(false, 'manual_button');
  }

  function performLogout(fromRemote, reason) {
    if (isLoggingOut) return;
    isLoggingOut = true;

    stopAudioAlertSequence();
    stopTitleAlert();
    closeDesktopNotification();
    if (warningTimer) clearTimeout(warningTimer);
    if (logoutTimer) clearTimeout(logoutTimer);
    if (countdownInterval) clearInterval(countdownInterval);
    if (backgroundCheckInterval) clearInterval(backgroundCheckInterval);

    if (!fromRemote && broadcastChannel) {
      try {
        broadcastChannel.postMessage({ type: 'LOGOUT_NOW', reason: reason });
      } catch (e) {}
    }

    const fallbackUrl = config.loginRedirectUrl || config.logoutUrl;
    const formData = new FormData();
    formData.append('action', 'wpinact_logout_now');
    formData.append('nonce', config.nonce);
    formData.append('return_url', window.location.href);
    formData.append('reason', (typeof reason === 'string' && reason.length > 0) ? reason : 'auto_timeout');

    fetch(config.ajaxUrl, {
      method: 'POST',
      body: formData,
      credentials: 'same-origin',
    })
      .then(function (response) {
        return response.json().catch(function () {
          return null;
        });
      })
      .then(function (payload) {
        const data = payload && payload.data ? payload.data : {};
        const targetRedirect = data.redirect || fallbackUrl;

        if (disableLogoutRedirect || data.no_redirect) {
          showLoggedOutModal(reason === 'manual_button' ? 'manual_logout' : 'inactivity_logout', targetRedirect);
          return;
        }

        window.location.href = targetRedirect;
      })
      .catch(function () {
        if (disableLogoutRedirect) {
          showLoggedOutModal(reason === 'manual_button' ? 'manual_logout' : 'inactivity_logout', fallbackUrl);
        } else {
          window.location.href = config.logoutUrl || fallbackUrl;
        }
      });
  }

  function checkActivityState() {
    // Sicurezza: nessun avviso nel titolo se il modal non è più visibile.
    if (!isModalVisible) {
      stopTitleAlert();
    }
    if (isLoggingOut || isSessionExpiredState) return;

    const now = Date.now();
    const remote = getStoredRemoteActivity();
    if (remote && remote > lastActivityTime) {
      if (isModalVisible && (now - remote) < warningMs) {
        hideWarningModal();
      }
      lastActivityTime = remote;
    }

    const elapsed = now - lastActivityTime;

    if (elapsed >= timeoutMs) {
      performLogout(false);
      return;
    }

    if (enableWarning && !isModalVisible && elapsed >= warningMs) {
      showWarningModal();
      return;
    }

    if (!isModalVisible && hasUnsyncedActivity && (now - lastServerSyncTime >= serverSyncIntervalMs)) {
      sendKeepAliveToServer(false);
    }
  }

  function checkAndShowWarning() {
    if (!enableWarning || isModalVisible || isLoggingOut || isSessionExpiredState) return;

    const now = Date.now();
    const remote = getStoredRemoteActivity();
    if (remote && remote > lastActivityTime) {
      lastActivityTime = remote;
    }

    const elapsed = now - lastActivityTime;
    if (elapsed < warningMs) {
      const remaining = warningMs - elapsed;
      warningTimer = setTimeout(checkAndShowWarning, Math.max(1000, remaining));
      return;
    }

    if (elapsed >= timeoutMs) {
      performLogout(false);
      return;
    }

    showWarningModal();
  }

  function checkAndPerformLogout() {
    if (isLoggingOut || isSessionExpiredState) return;

    const now = Date.now();
    const remote = getStoredRemoteActivity();
    if (remote && remote > lastActivityTime) {
      lastActivityTime = remote;
    }

    const elapsed = now - lastActivityTime;
    if (elapsed < timeoutMs) {
      const remaining = timeoutMs - elapsed;
      logoutTimer = setTimeout(checkAndPerformLogout, Math.max(1000, remaining));
      return;
    }

    performLogout(false);
  }

  function handleRemoteActivity(timestamp) {
    if (isSessionExpiredState) return;
    lastActivityTime = timestamp || Date.now();
    if (isModalVisible) {
      hideWarningModal();
    }
    resetTimers(false);
  }

  function resetTimers(notifyBroadcast) {
    if (isSessionExpiredState) return;
    lastActivityTime = Date.now();
    storeLocalActivity(lastActivityTime);

    if (warningTimer) clearTimeout(warningTimer);
    if (logoutTimer) clearTimeout(logoutTimer);

    if (enableWarning) {
      warningTimer = setTimeout(checkAndShowWarning, warningMs);
    }

    logoutTimer = setTimeout(checkAndPerformLogout, timeoutMs);

    if (notifyBroadcast && broadcastChannel) {
      try {
        broadcastChannel.postMessage({ type: 'USER_ACTIVE', timestamp: lastActivityTime });
      } catch (e) {}
    }
  }

  function onUserActivity(event) {
    if (isSessionExpiredState) return;
    unlockAudioContext();
    if (event && (event.type === 'click' || event.type === 'keydown' || event.type === 'touchstart')) {
      maybeRequestNotificationPermission();
    }

    // Quando il modal è aperto, movimenti casuali non resettano il timer:
    // l'utente deve cliccare esplicitamente "Rimani connesso".
    if (isModalVisible || isLoggingOut) {
      return;
    }

    if (event && (event.type === 'mousemove' || event.type === 'pointermove')) {
      if (lastMouseX !== null && lastMouseY !== null) {
        if (Math.abs(event.clientX - lastMouseX) <= 2 && Math.abs(event.clientY - lastMouseY) <= 2) {
          return;
        }
      }
      lastMouseX = event.clientX;
      lastMouseY = event.clientY;
    }

    const now = Date.now();
    lastActivityTime = now;
    hasUnsyncedActivity = true;
    storeLocalActivity(now);

    if (now - lastServerSyncTime >= serverSyncIntervalMs) {
      sendKeepAliveToServer(false);
    }

    if (!throttleResetTimeout) {
      throttleResetTimeout = setTimeout(function () {
        throttleResetTimeout = null;
        if (!isModalVisible && !isLoggingOut && !isSessionExpiredState) {
          resetTimers(true);
        }
      }, 1000);
    }
  }

  if (config.showLoggedOutImmediately) {
    try {
      const cleanUrl = new URL(window.location.href);
      if (cleanUrl.searchParams.has('wpinact_status')) {
        cleanUrl.searchParams.delete('wpinact_status');
        window.history.replaceState(null, '', cleanUrl.pathname + cleanUrl.search + cleanUrl.hash);
      }
    } catch (e) {}
    showLoggedOutModal(config.loggedOutStatus || 'closed_tab_expired', config.loginRedirectUrl || '');
    return;
  }

  // Nota: 'focus' è escluso dagli eventi di attività per evitare che il semplice ritorno
  // su una scheda già scaduta o inattiva resetti il conteggio prima del controllo timer.
  const events = [
    'mousemove', 'mousedown', 'mouseup', 'click', 'dblclick',
    'keydown', 'keypress', 'keyup',
    'touchstart', 'touchmove', 'touchend',
    'scroll', 'wheel',
    'pointerdown', 'pointermove', 'pointerup'
  ];

  events.forEach(function (eventName) {
    window.addEventListener(eventName, onUserActivity, { passive: true });
  });

  document.addEventListener('visibilitychange', function () {
    if (!document.hidden) {
      checkActivityState();
    }
  });

  window.addEventListener('focus', function () {
    checkActivityState();
  });

  backgroundCheckInterval = setInterval(checkActivityState, 15000);

  resetTimers(false);
})();
