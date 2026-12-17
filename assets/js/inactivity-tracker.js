/**
 * WP Inactivity Logout Pro - Client-side Tracker
 *
 * Gestisce il conteggio di inattività, la sincronizzazione keepalive verso il server
 * durante l'attività reale, la riproduzione audio sbloccata su user gesture con suoni locali
 * e ripetizioni configurabili, e l'avviso visivo sulla barra del titolo e sull'icona scheda.
 *
 * @package WPInactivityLogoutPro
 * @version 1.1.3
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
  const enableTitleAlert = config.enableTitleAlert !== false;

  let lastActivityTime = Date.now();
  let lastServerSyncTime = Date.now();
  let hasUnsyncedActivity = false;
  let keepAliveInFlight = false;
  let isLoggingOut = false;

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
  let audioRepeatTimers = [];

  // Title & Favicon alert state
  let originalDocumentTitle = document.title;
  let titleAlertInterval = null;
  let titleAlertToggle = false;
  let currentFormattedRemaining = '';
  let savedIconLinks = null;

  let broadcastChannel = null;
  if (config.enableMultiTabSync && typeof window.BroadcastChannel !== 'undefined') {
    try {
      broadcastChannel = new BroadcastChannel('wpinact_channel');
      broadcastChannel.onmessage = function (event) {
        if (!event.data) return;
        if (event.data.type === 'USER_ACTIVE') {
          handleRemoteActivity(event.data.timestamp);
        } else if (event.data.type === 'LOGOUT_NOW') {
          performLogout(true);
        }
      };
    } catch (e) {
      // Fallback via localStorage
    }
  }

  window.addEventListener('storage', function (e) {
    if (e.key === 'wpinact_last_activity' && e.newValue) {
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
    if (!config.enableAudioAlert) return;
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
    if (audioRepeatTimers.length > 0) {
      audioRepeatTimers.forEach(function (tid) {
        clearTimeout(tid);
      });
      audioRepeatTimers = [];
    }
  }

  function startAudioAlertSequence() {
    stopAudioAlertSequence();
    if (!config.enableAudioAlert) return;

    const repeatDelayMs = 2400;
    for (let i = 0; i < audioRepeatCount; i++) {
      const delay = i * repeatDelayMs;
      if (delay === 0) {
        playPresetChime(audioSoundPreset);
      } else {
        const tid = setTimeout(function () {
          if (isModalVisible && !isLoggingOut) {
            playPresetChime(audioSoundPreset);
          }
        }, delay);
        audioRepeatTimers.push(tid);
      }
    }
  }

  function getAlertFaviconDataUrl() {
    const svg =
      '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 64 64">' +
      '<circle cx="32" cy="32" r="30" fill="#dc2626"/>' +
      '<circle cx="32" cy="32" r="24" fill="#f59e0b"/>' +
      '<rect x="28" y="15" width="8" height="22" rx="4" fill="#ffffff"/>' +
      '<circle cx="32" cy="46" r="4.5" fill="#ffffff"/>' +
      '</svg>';
    return 'data:image/svg+xml,' + encodeURIComponent(svg);
  }

  function setAlertFavicon() {
    try {
      if (savedIconLinks === null) {
        const existing = Array.prototype.slice.call(
          document.querySelectorAll('link[rel*="icon"]')
        );
        savedIconLinks = existing.map(function (el) {
          return {
            el: el,
            href: el.getAttribute('href'),
            type: el.getAttribute('type'),
          };
        });
      }

      const alertHref = getAlertFaviconDataUrl();
      if (savedIconLinks.length > 0) {
        savedIconLinks.forEach(function (item) {
          item.el.setAttribute('type', 'image/svg+xml');
          item.el.setAttribute('href', alertHref);
        });
      } else {
        const link = document.createElement('link');
        link.id = 'wpinact-temp-favicon';
        link.rel = 'icon';
        link.type = 'image/svg+xml';
        link.href = alertHref;
        document.head.appendChild(link);
      }
    } catch (e) {}
  }

  function restoreFavicon() {
    try {
      const tempLink = document.getElementById('wpinact-temp-favicon');
      if (tempLink && tempLink.parentNode) {
        tempLink.parentNode.removeChild(tempLink);
      }
      if (Array.isArray(savedIconLinks)) {
        savedIconLinks.forEach(function (item) {
          if (item.href !== null) {
            item.el.setAttribute('href', item.href);
          } else {
            item.el.removeAttribute('href');
          }
          if (item.type !== null) {
            item.el.setAttribute('type', item.type);
          } else {
            item.el.removeAttribute('type');
          }
        });
      }
      savedIconLinks = null;
    } catch (e) {}
  }

  function startTitleAlert() {
    if (!enableTitleAlert) return;
    stopTitleAlert();

    originalDocumentTitle = document.title || '';
    titleAlertToggle = false;
    setAlertFavicon();

    const alertLabel = (config.strings && config.strings.tabAlertTitle)
      ? config.strings.tabAlertTitle
      : 'Session Expiring!';

    function tickTitle() {
      if (!isModalVisible) {
        stopTitleAlert();
        return;
      }
      titleAlertToggle = !titleAlertToggle;
      if (titleAlertToggle) {
        const timePart = currentFormattedRemaining ? ('[' + currentFormattedRemaining + '] ') : '';
        document.title = '\u26A0\uFE0F ' + timePart + alertLabel;
      } else {
        document.title = originalDocumentTitle;
      }
    }

    tickTitle();
    titleAlertInterval = setInterval(tickTitle, 1000);
  }

  function stopTitleAlert() {
    if (titleAlertInterval) {
      clearInterval(titleAlertInterval);
      titleAlertInterval = null;
    }
    if (originalDocumentTitle) {
      document.title = originalDocumentTitle;
    }
    restoreFavicon();
  }

  function createModalDOM() {
    const existing = document.getElementById('wpinact-modal-overlay');
    if (existing) {
      return existing;
    }

    const overlay = document.createElement('div');
    overlay.id = 'wpinact-modal-overlay';
    overlay.className = 'wpinact-overlay wpinact-hidden';
    overlay.setAttribute('role', 'dialog');
    overlay.setAttribute('aria-modal', 'true');
    overlay.setAttribute('aria-labelledby', 'wpinact-modal-title');

    overlay.innerHTML =
      '<div class="wpinact-modal-box">' +
        '<div class="wpinact-modal-header">' +
          '<div class="wpinact-modal-icon">' +
            '<svg viewBox="0 0 24 24" width="28" height="28" stroke="currentColor" stroke-width="2" fill="none" stroke-linecap="round" stroke-linejoin="round">' +
              '<circle cx="12" cy="12" r="10"></circle>' +
              '<polyline points="12 6 12 12 16 14"></polyline>' +
            '</svg>' +
          '</div>' +
          '<h2 id="wpinact-modal-title" class="wpinact-title"></h2>' +
        '</div>' +
        '<div class="wpinact-modal-body">' +
          '<p id="wpinact-modal-message" class="wpinact-message"></p>' +
          '<div class="wpinact-countdown-container">' +
            '<span id="wpinact-countdown-label" class="wpinact-countdown-label"></span>' +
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

    const strings = config.strings || {};
    document.getElementById('wpinact-modal-title').textContent = strings.modalTitle || '';
    document.getElementById('wpinact-modal-message').textContent = strings.modalMessage || '';
    document.getElementById('wpinact-countdown-label').textContent = strings.countdownLabel || '';
    document.getElementById('wpinact-btn-logout').textContent = strings.btnLogoutNow || '';
    document.getElementById('wpinact-btn-stay').textContent = strings.btnStayLogin || '';

    document.getElementById('wpinact-btn-stay').addEventListener('click', onStayLoggedIn);
    document.getElementById('wpinact-btn-logout').addEventListener('click', onLogoutClick);

    return overlay;
  }

  function showWarningModal() {
    if (isModalVisible || !enableWarning || isLoggingOut) return;
    isModalVisible = true;

    const overlay = createModalDOM();
    overlay.classList.remove('wpinact-hidden');
    overlay.classList.add('wpinact-visible');

    const timerDisplay = document.getElementById('wpinact-countdown-timer');
    const progressBar = document.getElementById('wpinact-progress-bar');
    const totalCountdownWindow = Math.max(1000, timeoutMs - warningMs);
    const deadline = lastActivityTime + timeoutMs;

    function updateCountdown() {
      const now = Date.now();
      const remainingMs = Math.max(0, deadline - now);
      const totalSec = Math.ceil(remainingMs / 1000);
      const minutes = Math.floor(totalSec / 60);
      const seconds = totalSec % 60;
      const formatted =
        (minutes < 10 ? '0' : '') + minutes + ':' +
        (seconds < 10 ? '0' : '') + seconds;

      currentFormattedRemaining = formatted;

      if (timerDisplay) {
        timerDisplay.textContent = formatted;
      }

      if (progressBar) {
        const percent = Math.max(0, Math.min(100, (remainingMs / totalCountdownWindow) * 100));
        progressBar.style.width = percent + '%';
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

    const stayBtn = document.getElementById('wpinact-btn-stay');
    if (stayBtn) {
      try {
        stayBtn.focus({ preventScroll: true });
      } catch (e) {}
    }
  }

  function hideWarningModal() {
    if (!isModalVisible) return;
    isModalVisible = false;
    currentFormattedRemaining = '';

    stopAudioAlertSequence();
    stopTitleAlert();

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

  function sendKeepAliveToServer(forceSync) {
    if (isLoggingOut || keepAliveInFlight) return;
    if (!forceSync && !hasUnsyncedActivity) return;

    keepAliveInFlight = true;
    const formData = new FormData();
    formData.append('action', 'wpinact_keepalive');
    formData.append('nonce', config.nonce);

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
          window.location.href = result.payload.data.redirect || config.loginRedirectUrl || config.logoutUrl;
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
    hasUnsyncedActivity = true;
    resetTimers(true);
    sendKeepAliveToServer(true);

    if (broadcastChannel) {
      broadcastChannel.postMessage({ type: 'USER_ACTIVE', timestamp: Date.now() });
    }
  }

  function onLogoutClick() {
    if (broadcastChannel) {
      broadcastChannel.postMessage({ type: 'LOGOUT_NOW' });
    }
    try {
      localStorage.setItem('wpinact_logout_trigger', String(Date.now()));
    } catch (e) {}
    performLogout(false);
  }

  function performLogout(fromRemote) {
    if (isLoggingOut) return;
    isLoggingOut = true;

    stopAudioAlertSequence();
    stopTitleAlert();
    if (warningTimer) clearTimeout(warningTimer);
    if (logoutTimer) clearTimeout(logoutTimer);
    if (countdownInterval) clearInterval(countdownInterval);
    if (backgroundCheckInterval) clearInterval(backgroundCheckInterval);

    if (!fromRemote && broadcastChannel) {
      try {
        broadcastChannel.postMessage({ type: 'LOGOUT_NOW' });
      } catch (e) {}
    }

    const fallbackUrl = config.loginRedirectUrl || config.logoutUrl;
    const formData = new FormData();
    formData.append('action', 'wpinact_logout_now');
    formData.append('nonce', config.nonce);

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
        if (payload && payload.data && payload.data.redirect) {
          window.location.href = payload.data.redirect;
        } else {
          window.location.href = fallbackUrl;
        }
      })
      .catch(function () {
        window.location.href = config.logoutUrl || fallbackUrl;
      });
  }

  function checkActivityState() {
    if (isLoggingOut) return;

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
    if (!enableWarning || isModalVisible || isLoggingOut) return;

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
    if (isLoggingOut) return;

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
    lastActivityTime = timestamp || Date.now();
    if (isModalVisible) {
      hideWarningModal();
    }
    resetTimers(false);
  }

  function resetTimers(notifyBroadcast) {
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
    unlockAudioContext();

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
        if (!isModalVisible && !isLoggingOut) {
          resetTimers(true);
        }
      }, 1000);
    }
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
