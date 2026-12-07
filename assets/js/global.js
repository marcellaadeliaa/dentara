/**
 * DENTARA GLOBAL JAVASCRIPT & SPA ENGINE
 * File: assets/js/global.js
 */

window.DENTARA = window.DENTARA || {};

(function() {
  'use strict';

  // ====================================================================
  // 1. PROGRESS BAR HELPER
  // ====================================================================
  const ProgressBar = {
    el: null,
    visible: false,
    hideTimer: null,
    resetTimer: null,
    init() {
      if (!this.el) {
        this.el = document.getElementById('spa-progress-bar');
        if (!this.el) {
          this.el = document.createElement('div');
          this.el.id = 'spa-progress-bar';
          document.body.appendChild(this.el);
        }
      }
    },
    start() {
      this.init();
      clearTimeout(this.hideTimer);
      clearTimeout(this.resetTimer);
      this.visible = true;
      this.el.style.opacity = '1';
      this.el.style.width = '35%';
    },
    advance() {
      if (this.el && this.visible) this.el.style.width = '78%';
    },
    finish() {
      clearTimeout(this.hideTimer);
      clearTimeout(this.resetTimer);
      if (!this.el || !this.visible) {
        this.visible = false;
        return;
      }
      this.visible = false;
      this.el.style.width = '100%';
      this.hideTimer = setTimeout(() => {
        if (this.el) this.el.style.opacity = '0';
        this.resetTimer = setTimeout(() => {
          if (this.el) this.el.style.width = '0%';
        }, 150);
      }, 60);
    }
  };

  // ====================================================================
  // 2. SWEETALERT2 HELPERS (GANTI SEMUA WINDOW.ALERT & CONFIRM)
  // ====================================================================
  DENTARA.toast = function(type, title, message = '') {
    if (typeof Swal === 'undefined') {
      console.log(`[Toast ${type}] ${title}: ${message}`);
      return;
    }
    const Toast = Swal.mixin({
      toast: true,
      position: 'top-end',
      showConfirmButton: false,
      timer: 3500,
      timerProgressBar: true,
      didOpen: (toast) => {
        toast.addEventListener('mouseenter', Swal.stopTimer);
        toast.addEventListener('mouseleave', Swal.resumeTimer);
      }
    });
    Toast.fire({
      icon: type || 'success',
      title: title,
      text: message
    });
  };
  DENTARA.showToast = DENTARA.toast;

  DENTARA.alert = function(type, title, text = '') {
    if (typeof Swal === 'undefined') {
      window.alert(title + "\n" + text);
      return Promise.resolve();
    }
    return Swal.fire({
      icon: type || 'info',
      title: title,
      html: text,
      confirmButtonText: 'Mengerti',
      buttonsStyling: true
    });
  };

  DENTARA.confirm = function(title, text, confirmText = 'Ya, Lanjutkan', cancelText = 'Batal') {
    if (typeof Swal === 'undefined') {
      return Promise.resolve(window.confirm(title + "\n" + text));
    }
    return Swal.fire({
      title: title,
      html: text,
      icon: 'question',
      showCancelButton: true,
      confirmButtonText: confirmText,
      cancelButtonText: cancelText,
      reverseButtons: true
    }).then(result => result.isConfirmed);
  };

  // ====================================================================
  // 3. DARK MODE ENGINE
  // ====================================================================
  DENTARA.initDarkMode = function() {
    const savedTheme = localStorage.getItem('dentara_theme');
    const prefersDark = window.matchMedia && window.matchMedia('(prefers-color-scheme: dark)').matches;
    
    if (savedTheme === 'dark' || (!savedTheme && prefersDark)) {
      document.documentElement.setAttribute('data-theme', 'dark');
    } else {
      document.documentElement.setAttribute('data-theme', 'light');
    }
    this.updateThemeToggleIcons();
  };

  DENTARA.toggleDarkMode = function() {
    const current = document.documentElement.getAttribute('data-theme');
    const next = current === 'dark' ? 'light' : 'dark';
    document.documentElement.setAttribute('data-theme', next);
    localStorage.setItem('dentara_theme', next);
    this.updateThemeToggleIcons();
  };

  DENTARA.updateThemeToggleIcons = function() {
    const isDark = document.documentElement.getAttribute('data-theme') === 'dark';
    const toggles = document.querySelectorAll('.theme-toggle-btn');
    toggles.forEach(btn => {
      const icon = btn.querySelector('i');
      if (icon) {
        icon.className = isDark ? 'bx bx-sun' : 'bx bx-moon';
      }
    });
  };

  // ====================================================================
  // 4. NUMBER COUNT-UP ANIMATION
  // ====================================================================
  DENTARA.countUp = function(el, target, duration = 1500) {
    if (!el) return;
    const start = 0;
    const startTime = performance.now();
    const updateCount = (currentTime) => {
      const elapsed = currentTime - startTime;
      const progress = Math.min(elapsed / duration, 1);
      // Ease out cubic
      const current = Math.floor(start + (target - start) * (1 - Math.pow(1 - progress, 3)));
      el.textContent = current.toLocaleString('id-ID');
      if (progress < 1) {
        requestAnimationFrame(updateCount);
      } else {
        el.textContent = target.toLocaleString('id-ID');
      }
    };
    requestAnimationFrame(updateCount);
  };

  // ====================================================================
  // 5. SIDEBAR DRAWER TOGGLE (STAFF)
  // ====================================================================
  DENTARA.toggleSidebar = function() {
    const sidebar = document.querySelector('.staff-sidebar');
    const overlay = document.querySelector('.sidebar-overlay');
    if (sidebar && overlay) {
      sidebar.classList.toggle('is-open');
      overlay.classList.toggle('is-open');
    }
  };

  DENTARA.closeSidebar = function() {
    const sidebar = document.querySelector('.staff-sidebar');
    const overlay = document.querySelector('.sidebar-overlay');
    if (sidebar && overlay) {
      sidebar.classList.remove('is-open');
      overlay.classList.remove('is-open');
    }
  };

  // ====================================================================
  // 6. SPA INTERCEPTOR, LIFECYCLE & SMOOTH CONTENT SWAP
  // ====================================================================
  const loadedExternalScripts = new Set();
  const pageCleanups = Array.isArray(window.DENTARA._pendingCleanups)
    ? window.DENTARA._pendingCleanups.splice(0)
    : [];
  let currentAbortController = null;
  let navigationToken = 0;
  let progressDelayTimer = null;
  let loadingDelayTimer = null;
  let enterAnimTimer = null;
  let appInitialized = false;

  // Short-TTL in-memory prefetch cache for instant public menu switching
  const prefetchCache = new Map();
  const inFlightPrefetches = new Map();
  let hoverPrefetchTimer = null;
  const MAX_PREFETCH_ENTRIES = 20;

  function getPrefetchPolicy(targetUrl, shellType) {
    if (shellType !== 'public') return null;
    const path = targetUrl.pathname;
    if (
      path.includes('logout.php') ||
      path.includes('kuitansi.php') ||
      path.includes('login_staff.php') ||
      path.includes('login_pasien.php') ||
      path.includes('daftar_pasien.php') ||
      path.includes('/admin/') ||
      path.includes('/dokter/') ||
      path.includes('/resepsionis/') ||
      path.includes('/apoteker/') ||
      path.includes('/kasir/') ||
      path.includes('/pasien/') ||
      path.includes('/api/') ||
      path.includes('/process/') ||
      path.includes('/tv/')
    ) {
      return null;
    }
    if (path.endsWith('/tracker.php') || path.endsWith('/booking.php') || path.endsWith('/booking_sukses.php')) {
      return { onHover: false, onPress: true, ttl: 3000 };
    }
    return { onHover: true, onPress: true, ttl: 15000 };
  }

  function clearPrefetchCache() {
    prefetchCache.clear();
  }

  function setPrefetchCache(href, data, ttl) {
    if (prefetchCache.size >= MAX_PREFETCH_ENTRIES) {
      const oldestKey = prefetchCache.keys().next().value;
      if (oldestKey) prefetchCache.delete(oldestKey);
    }
    prefetchCache.set(href, {
      ...data,
      expiresAt: Date.now() + ttl
    });
  }

  function getCachedPage(href) {
    const entry = prefetchCache.get(href);
    if (!entry) return null;
    if (Date.now() > entry.expiresAt) {
      prefetchCache.delete(href);
      return null;
    }
    return entry;
  }

  function fetchPagePayload(href, shellType, signal) {
    return fetch(href, {
      headers: {
        'X-Requested-With': 'XMLHttpRequest',
        'X-Dentara-SPA': '1',
        'X-Dentara-Shell': shellType
      },
      signal
    }).then(async (response) => {
      if (!response.ok) {
        throw new Error('HTTP ' + response.status);
      }
      const htmlText = await response.text();
      return {
        htmlText,
        finalUrl: response.url || href
      };
    });
  }

  function prefetchUrl(href, trigger) {
    const shellType = getLayoutShellType(document);
    let targetUrl;
    try {
      targetUrl = new URL(href, window.location.origin);
    } catch (_) {
      return;
    }
    if (targetUrl.origin !== window.location.origin) return;
    if (targetUrl.href === window.location.href) return;

    const policy = getPrefetchPolicy(targetUrl, shellType);
    if (!policy) return;
    if (trigger === 'hover' && !policy.onHover) return;
    if (trigger === 'press' && !policy.onPress) return;

    if (getCachedPage(targetUrl.href) || inFlightPrefetches.has(targetUrl.href)) {
      return;
    }

    const reqPromise = fetchPagePayload(targetUrl.href, shellType)
      .then((payload) => {
        setPrefetchCache(targetUrl.href, payload, policy.ttl);
        return payload;
      })
      .catch(() => null)
      .finally(() => {
        inFlightPrefetches.delete(targetUrl.href);
      });

    inFlightPrefetches.set(targetUrl.href, reqPromise);
  }

  DENTARA.onLeave = function(fn) {
    if (typeof fn === 'function') {
      pageCleanups.push(fn);
    }
  };

  DENTARA._runCleanups = function() {
    while (pageCleanups.length > 0) {
      const fn = pageCleanups.pop();
      try {
        fn();
      } catch (err) {
        console.warn('SPA cleanup error:', err);
      }
    }
  };

  function getLayoutShellType(doc) {
    if (doc.querySelector('.staff-sidebar')) return 'staff';
    if (doc.querySelector('.patient-navbar')) return 'pasien';
    if (doc.querySelector('.public-navbar')) return 'public';
    return 'unknown';
  }

  function registerInitialExternalScripts() {
    document.querySelectorAll('script[src]').forEach(s => {
      try {
        loadedExternalScripts.add(new URL(s.src, window.location.origin).href);
      } catch (_) {}
    });
  }

  function loadExternalScript(srcAttr, attributes) {
    const absUrl = new URL(srcAttr, window.location.origin).href;
    if (loadedExternalScripts.has(absUrl)) {
      return Promise.resolve();
    }
    return new Promise((resolve) => {
      const s = document.createElement('script');
      attributes.forEach(attr => s.setAttribute(attr.name, attr.value));
      s.src = absUrl;
      s.onload = () => {
        loadedExternalScripts.add(absUrl);
        resolve();
      };
      s.onerror = () => {
        console.warn('SPA external script failed to load:', absUrl);
        resolve();
      };
      document.head.appendChild(s);
    });
  }

  async function executeScripts(container) {
    const scripts = Array.from(container.querySelectorAll('script'));
    for (const oldScript of scripts) {
      const srcAttr = oldScript.getAttribute('src');
      const attrs = Array.from(oldScript.attributes);
      if (srcAttr) {
        await loadExternalScript(srcAttr, attrs);
        continue;
      }

      const code = (oldScript.textContent || '').trim();
      if (!code) continue;

      const newScript = document.createElement('script');
      attrs.forEach(attr => newScript.setAttribute(attr.name, attr.value));
      newScript.textContent = code;
      try {
        document.body.appendChild(newScript);
      } catch (err) {
        console.error('SPA inline script error:', err);
      } finally {
        if (newScript.parentNode) {
          newScript.parentNode.removeChild(newScript);
        }
      }
    }
  }

  function getNavLinkGroupKey(el, absHref) {
    const group = el.classList.contains('bottom-nav-link') ? 'bottom' : 'main';
    return `${group}|${absHref}`;
  }

  function syncNavigationState(doc, url, activeKey = '') {
    if (activeKey) {
      const publicLinks = document.querySelectorAll('.nav-link-public[data-nav-key]');
      if (publicLinks.length > 0) {
        publicLinks.forEach(pl => {
          const isMatch = pl.getAttribute('data-nav-key') === activeKey;
          pl.classList.toggle('active', isMatch);
          pl.classList.remove('text-primary', 'font-bold');
        });
        return;
      }
    }

    const selector = '.nav-link, .patient-nav-item, .bottom-nav-link, .nav-link-public';
    const currentLinks = Array.from(document.querySelectorAll(selector));
    const fetchedLinks = Array.from(doc.querySelectorAll(selector));

    if (fetchedLinks.length > 0) {
      const activeTargets = new Set();
      const fetchedByKey = new Map();

      fetchedLinks.forEach(fl => {
        const href = fl.getAttribute('href');
        if (!href) return;
        let absHref = href;
        try {
          absHref = new URL(href, window.location.origin).href;
        } catch (_) {}
        const key = getNavLinkGroupKey(fl, absHref);
        if (fl.classList.contains('active') || fl.classList.contains('text-primary')) {
          activeTargets.add(key);
        }
        fetchedByKey.set(key, fl);
      });

      currentLinks.forEach(cl => {
        const href = cl.getAttribute('href');
        if (!href) return;
        let absHref = href;
        try {
          absHref = new URL(href, window.location.origin).href;
        } catch (_) {}
        const key = getNavLinkGroupKey(cl, absHref);

        cl.classList.toggle('active', activeTargets.has(key));
        if (cl.classList.contains('nav-link-public')) {
          cl.classList.remove('text-primary', 'font-bold');
        }

        const matchedFetched = fetchedByKey.get(key);
        if (matchedFetched) {
          const curBadge = cl.querySelector('.nav-badge, .badge');
          const newBadge = matchedFetched.querySelector('.nav-badge, .badge');
          if (newBadge && !curBadge) {
            cl.appendChild(newBadge.cloneNode(true));
          } else if (!newBadge && curBadge) {
            curBadge.remove();
          } else if (newBadge && curBadge) {
            curBadge.textContent = newBadge.textContent;
          }
        }
      });
      return;
    }

    DENTARA.updateActiveNavLink(url);
  }

  DENTARA.loadPage = async function(url, pushState = true) {
    const contentArea = document.getElementById('content-area');
    if (!contentArea) {
      window.location.href = url;
      return;
    }

    let targetUrl;
    try {
      targetUrl = new URL(url, window.location.origin);
    } catch (_) {
      window.location.href = url;
      return;
    }

    if (pushState && targetUrl.href === window.location.href) {
      try {
        window.scrollTo({ top: 0, left: 0, behavior: 'smooth' });
      } catch (_) {
        window.scrollTo(0, 0);
      }
      return;
    }

    const myToken = ++navigationToken;
    const currentShell = getLayoutShellType(document);
    if (currentAbortController) {
      currentAbortController.abort();
    }
    clearTimeout(progressDelayTimer);
    clearTimeout(loadingDelayTimer);
    clearTimeout(enterAnimTimer);
    currentAbortController = new AbortController();

    // Update active navbar indicator optimistically for instant visual feedback
    DENTARA.updateActiveNavLink(targetUrl.href);

    // Check short-TTL prefetch cache or join an already in-flight prefetch
    const cached = getCachedPage(targetUrl.href);
    const inFlight = !cached ? inFlightPrefetches.get(targetUrl.href) : null;

    if (!cached) {
      // Only show top loading bar if fetch actually takes >150ms (eliminates flicker/loading feel on fast loads)
      progressDelayTimer = setTimeout(() => {
        if (myToken === navigationToken) {
          ProgressBar.start();
        }
      }, 150);

      // Only apply subtle content dimming if response takes >300ms
      loadingDelayTimer = setTimeout(() => {
        if (myToken === navigationToken) {
          contentArea.classList.add('spa-is-loading');
        }
      }, 300);
    }

    try {
      let payload = cached;
      if (!payload && inFlight) {
        payload = await inFlight;
      }
      if (!payload) {
        payload = await fetchPagePayload(targetUrl.href, currentShell, currentAbortController.signal);
        const policy = getPrefetchPolicy(targetUrl, currentShell);
        if (policy && policy.ttl > 0) {
          setPrefetchCache(targetUrl.href, payload, policy.ttl);
        }
      }

      if (myToken !== navigationToken) return;

      ProgressBar.advance();
      const { htmlText, finalUrl } = payload;

      const parser = new DOMParser();
      const doc = parser.parseFromString(htmlText, 'text/html');

      const partialRoot = doc.querySelector('[data-dentara-spa="1"]');
      const newContent = doc.getElementById('content-area');
      const nextShell = partialRoot
        ? (partialRoot.getAttribute('data-shell') || 'unknown')
        : getLayoutShellType(doc);

      if (!newContent || currentShell !== nextShell) {
        window.location.href = finalUrl;
        return;
      }

      const nextTitle = partialRoot
        ? (partialRoot.getAttribute('data-title') || '')
        : (doc.title || '');
      const nextActiveKey = partialRoot
        ? (partialRoot.getAttribute('data-active') || '')
        : '';

      // Cek flash toast dari SPA partial jika ada
      let partialFlash = null;
      if (partialRoot) {
        const flashEl = partialRoot.querySelector('script[data-dentara-flash="1"]');
        if (flashEl && flashEl.textContent) {
          try {
            partialFlash = JSON.parse(flashEl.textContent);
          } catch (_) {}
        }
      }

      // Clean up timers, listeners, or media streams registered by the outgoing page
      DENTARA._runCleanups();

      clearTimeout(progressDelayTimer);
      clearTimeout(loadingDelayTimer);
      try {
        contentArea.classList.remove('spa-is-loading', 'fade-in', 'spa-enter');
        contentArea.style.opacity = '1';

        if (nextTitle) {
          document.title = nextTitle;
        }

        if (!partialRoot) {
          const currentTopbarTitle = document.querySelector('.staff-topbar h2');
          const newTopbarTitle = doc.querySelector('.staff-topbar h2');
          if (currentTopbarTitle && newTopbarTitle) {
            currentTopbarTitle.innerHTML = newTopbarTitle.innerHTML;
          }
        }

        syncNavigationState(doc, finalUrl, nextActiveKey);

        // Swap DOM cleanly at top of viewport without smooth-scroll lag
        try {
          window.scrollTo({ top: 0, left: 0, behavior: 'instant' });
        } catch (_) {
          window.scrollTo(0, 0);
        }
        contentArea.innerHTML = newContent.innerHTML;
        void contentArea.offsetWidth;
        contentArea.classList.add('spa-enter');
        enterAnimTimer = setTimeout(() => {
          contentArea.classList.remove('spa-enter');
        }, 140);

        if (pushState) {
          window.history.pushState({ url: finalUrl }, nextTitle || document.title, finalUrl);
        } else {
          window.history.replaceState({ url: finalUrl }, nextTitle || document.title, finalUrl);
        }

        // Prevent mouse-clicked sidebar/nav links from showing persistent focus ring
        if (document.activeElement && document.activeElement.closest('.staff-sidebar, .patient-navbar, .bottom-nav, .public-navbar')) {
          document.activeElement.blur();
        }

        DENTARA.closeSidebar();

        await executeScripts(newContent);
        if (myToken !== navigationToken) return;

        if (partialFlash && partialFlash.type) {
          DENTARA.toast(partialFlash.type, partialFlash.title, partialFlash.message);
        }

        document.dispatchEvent(new CustomEvent('dentara:page-loaded', { detail: { url: finalUrl } }));
      } finally {
        contentArea.classList.remove('spa-is-loading');
        contentArea.style.opacity = '1';
        ProgressBar.finish();
      }
    } catch (err) {
      clearTimeout(progressDelayTimer);
      clearTimeout(loadingDelayTimer);
      contentArea.classList.remove('spa-is-loading');
      contentArea.style.opacity = '1';
      if (err && err.name === 'AbortError') {
        return;
      }
      console.warn('SPA Navigation failed, falling back to full reload:', err);
      ProgressBar.finish();
      window.location.href = targetUrl.href;
    }
  };

  DENTARA.updateActiveNavLink = function(url) {
    const links = document.querySelectorAll('.nav-link, .patient-nav-item, .bottom-nav-link, .nav-link-public');
    let path = new URL(url, window.location.origin).pathname;
    if (path.endsWith('/')) path += 'index.php';
    links.forEach(link => {
      try {
        let linkPath = new URL(link.href, window.location.origin).pathname;
        if (linkPath.endsWith('/')) linkPath += 'index.php';
        link.classList.toggle('active', linkPath === path);
        if (link.classList.contains('nav-link-public')) {
          link.classList.remove('text-primary', 'font-bold');
        }
      } catch (_) {}
    });
  };

  // ====================================================================
  // 7. ONE-TIME EVENT LISTENERS SETUP
  // ====================================================================
  function initApp() {
    if (appInitialized) return;
    appInitialized = true;

    registerInitialExternalScripts();
    DENTARA.initDarkMode();

    if (window.history && window.history.replaceState) {
      window.history.replaceState({ url: window.location.href }, document.title, window.location.href);
    }

    // Prefetch public navigation links on hover intent & pointerdown for instant switching
    function getPrefetchableLink(target) {
      const link = target && target.closest ? target.closest('a') : null;
      if (!link) return null;
      const href = link.getAttribute('href');
      if (!href || href.startsWith('#') || href.startsWith('javascript:') ||
          href.startsWith('tel:') || href.startsWith('mailto:') ||
          link.getAttribute('target') === '_blank' ||
          link.hasAttribute('download') ||
          link.classList.contains('no-spa')) {
        return null;
      }
      return link;
    }

    document.body.addEventListener('pointerover', function(e) {
      const link = getPrefetchableLink(e.target);
      if (!link) return;
      clearTimeout(hoverPrefetchTimer);
      hoverPrefetchTimer = setTimeout(() => {
        prefetchUrl(link.href, 'hover');
      }, 65);
    }, { passive: true });

    document.body.addEventListener('pointerout', function(e) {
      if (e.target && e.target.closest && e.target.closest('a')) {
        clearTimeout(hoverPrefetchTimer);
      }
    }, { passive: true });

    document.body.addEventListener('pointerdown', function(e) {
      if (e.button !== 0) return;
      const link = getPrefetchableLink(e.target);
      if (!link) return;
      clearTimeout(hoverPrefetchTimer);
      prefetchUrl(link.href, 'press');
    }, { passive: true });

    document.body.addEventListener('submit', function() {
      clearPrefetchCache();
    });

    // Intercept clicks on internal links
    document.body.addEventListener('click', function(e) {
      if (e.defaultPrevented || e.metaKey || e.ctrlKey || e.shiftKey || e.altKey || e.button !== 0) {
        return;
      }

      const link = e.target.closest('a');
      if (!link) return;

      const href = link.getAttribute('href');
      // Lewatkan jika link luar, link aksi, atau download
      if (!href || href.startsWith('#') || href.startsWith('javascript:') ||
          href.startsWith('tel:') || href.startsWith('mailto:') ||
          link.getAttribute('target') === '_blank' ||
          link.hasAttribute('download') ||
          link.classList.contains('no-spa')) {
        return;
      }

      let targetUrl;
      try {
        targetUrl = new URL(link.href, window.location.origin);
      } catch (_) {
        return;
      }

      if (targetUrl.origin === window.location.origin) {
        // Jangan intercept logout, print langsung, atau halaman auth terpisah
        if (targetUrl.pathname.includes('logout.php') ||
            targetUrl.pathname.includes('kuitansi.php') ||
            targetUrl.pathname.includes('login_staff.php') ||
            targetUrl.pathname.includes('login_pasien.php')) {
          return;
        }
        e.preventDefault();
        DENTARA.loadPage(targetUrl.href, true);
      }
    });

    // Handle Back/Forward history buttons
    window.addEventListener('popstate', function(e) {
      if (e.state && e.state.url) {
        DENTARA.loadPage(e.state.url, false);
      } else {
        DENTARA.loadPage(window.location.href, false);
      }
    });

    // Check PHP Flash Message from session (show once only)
    if (window.dentaraFlash && window.dentaraFlash.type) {
      const flash = window.dentaraFlash;
      window.dentaraFlash = null;
      DENTARA.toast(flash.type, flash.title, flash.message);
    }
  }

  if (document.readyState === 'loading') {
    document.addEventListener('DOMContentLoaded', initApp, { once: true });
  } else {
    initApp();
  }

})();

