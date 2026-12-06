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
      this.el.style.opacity = '1';
      this.el.style.width = '30%';
    },
    advance() {
      if (this.el) this.el.style.width = '75%';
    },
    finish() {
      if (this.el) {
        this.el.style.width = '100%';
        setTimeout(() => {
          this.el.style.opacity = '0';
          setTimeout(() => {
            if (this.el) this.el.style.width = '0%';
          }, 300);
        }, 200);
      }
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
  let loadingDelayTimer = null;
  let enterAnimTimer = null;
  let appInitialized = false;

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

  function syncNavigationState(doc, url) {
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
        if (fl.classList.contains('active')) {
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

    const myToken = ++navigationToken;
    if (currentAbortController) {
      currentAbortController.abort();
    }
    clearTimeout(loadingDelayTimer);
    clearTimeout(enterAnimTimer);
    currentAbortController = new AbortController();

    ProgressBar.start();

    // Only apply subtle dimming if response takes noticeable time (>100ms)
    // so fast transitions have zero white flash or blank screen.
    loadingDelayTimer = setTimeout(() => {
      if (myToken === navigationToken) {
        contentArea.classList.add('spa-is-loading');
      }
    }, 100);

    try {
      const response = await fetch(targetUrl.href, {
        headers: { 'X-Requested-With': 'XMLHttpRequest' },
        signal: currentAbortController.signal
      });

      if (myToken !== navigationToken) return;

      if (!response.ok) {
        throw new Error('HTTP ' + response.status);
      }

      ProgressBar.advance();
      const htmlText = await response.text();
      if (myToken !== navigationToken) return;

      const parser = new DOMParser();
      const doc = parser.parseFromString(htmlText, 'text/html');

      const newContent = doc.getElementById('content-area');
      const currentShell = getLayoutShellType(document);
      const nextShell = getLayoutShellType(doc);
      if (!newContent || currentShell !== nextShell) {
        window.location.href = response.url || targetUrl.href;
        return;
      }

      const finalUrl = response.url || targetUrl.href;

      // Clean up timers, listeners, or media streams registered by the outgoing page
      DENTARA._runCleanups();

      clearTimeout(loadingDelayTimer);
      try {
        contentArea.classList.remove('spa-is-loading', 'fade-in', 'spa-enter');
        contentArea.style.opacity = '1';

        if (doc.title) {
          document.title = doc.title;
        }

        const currentTopbarTitle = document.querySelector('.staff-topbar h2');
        const newTopbarTitle = doc.querySelector('.staff-topbar h2');
        if (currentTopbarTitle && newTopbarTitle) {
          currentTopbarTitle.innerHTML = newTopbarTitle.innerHTML;
        }

        syncNavigationState(doc, finalUrl);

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
        }, 220);

        if (pushState) {
          window.history.pushState({ url: finalUrl }, doc.title || document.title, finalUrl);
        } else {
          window.history.replaceState({ url: finalUrl }, doc.title || document.title, finalUrl);
        }

        // Prevent mouse-clicked sidebar/nav links from showing persistent focus ring
        if (document.activeElement && document.activeElement.closest('.staff-sidebar, .patient-navbar, .bottom-nav, .public-navbar')) {
          document.activeElement.blur();
        }

        DENTARA.closeSidebar();

        await executeScripts(newContent);
        if (myToken !== navigationToken) return;

        document.dispatchEvent(new CustomEvent('dentara:page-loaded', { detail: { url: finalUrl } }));
      } finally {
        contentArea.classList.remove('spa-is-loading');
        contentArea.style.opacity = '1';
        ProgressBar.finish();
      }
    } catch (err) {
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
    const path = new URL(url, window.location.origin).pathname;
    links.forEach(link => {
      try {
        const linkPath = new URL(link.href, window.location.origin).pathname;
        link.classList.toggle('active', linkPath === path);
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

