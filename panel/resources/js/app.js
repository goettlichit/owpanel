// Tabler's JavaScript includes Bootstrap's components (dropdowns, modals,
// collapse for the mobile navigation, closing alerts).
import '@tabler/core/dist/js/tabler.esm.min.js';
import './alpine.js';

// Success messages close by themselves; warnings and errors stay until the
// user closes them (<x-flash :toast="true">, docs/DESIGN.md "Hinweise").
// At least eight seconds, longer for long texts (about 15 characters per
// second), at most 20. Pointer or focus on the message pauses the clock.
const AUTOHIDE_MIN_MS = 8000;
const AUTOHIDE_MAX_MS = 20000;

function autohide(toast) {
    const length = toast.textContent.trim().length;
    let remaining = Math.min(AUTOHIDE_MAX_MS, Math.max(AUTOHIDE_MIN_MS, length * 66));
    let started = Date.now();
    let timer = null;

    const close = () => toast.querySelector('[data-bs-dismiss="alert"]')?.click();
    const run = () => {
        started = Date.now();
        timer = setTimeout(close, remaining);
    };
    const pause = () => {
        if (timer !== null) {
            clearTimeout(timer);
            timer = null;
            remaining = Math.max(2000, remaining - (Date.now() - started));
        }
    };

    toast.addEventListener('mouseenter', pause);
    toast.addEventListener('focusin', pause);
    toast.addEventListener('mouseleave', () => timer === null && run());
    toast.addEventListener('focusout', () => timer === null && run());
    run();
}

document.querySelectorAll('[data-ow-autohide]').forEach(autohide);

const ICONS = { success: 'check', warning: 'alert-triangle', danger: 'alert-circle' };

// Toasts from Livewire components, e.g. when a server task finishes:
// $this->dispatch('owpanel-toast', type: 'success', message: '…').
// Same markup as <x-flash>; the text is set as text, never as HTML.
window.addEventListener('owpanel-toast', (event) => {
    const stack = document.querySelector('.ow-toasts-stack');
    const type = Object.hasOwn(ICONS, event.detail?.type) ? event.detail.type : 'warning';
    if (!stack || typeof event.detail?.message !== 'string') {
        return;
    }

    const toast = document.createElement('div');
    toast.className = `alert alert-${type} alert-dismissible ow-toast`;
    toast.setAttribute('role', type === 'success' ? 'status' : 'alert');

    const row = document.createElement('div');
    row.className = 'd-flex';
    const icon = document.createElement('i');
    icon.className = `ti ti-${ICONS[type]} alert-icon`;
    icon.setAttribute('aria-hidden', 'true');
    const text = document.createElement('div');
    text.textContent = event.detail.message;
    row.append(icon, text);

    const close = document.createElement('button');
    close.type = 'button';
    close.className = 'btn-close';
    close.dataset.bsDismiss = 'alert';
    close.setAttribute('aria-label', stack.dataset.closeLabel ?? 'Close');

    toast.append(row, close);
    stack.append(toast);
    if (type === 'success') {
        autohide(toast);
    }
});

// Copy buttons (<x-copy-button>). The Clipboard API exists only in a
// secure context (HTTPS or localhost); a panel reached over plain HTTP,
// e.g. by IP before it has a certificate, falls back to a hidden textarea.
function copyFallback(text) {
    const area = document.createElement('textarea');
    area.value = text;
    area.setAttribute('readonly', '');
    area.style.position = 'fixed';
    area.style.opacity = '0';
    document.body.append(area);
    area.select();
    try {
        return document.execCommand('copy');
    } finally {
        area.remove();
    }
}

async function copyText(text) {
    if (navigator.clipboard && window.isSecureContext) {
        try {
            await navigator.clipboard.writeText(text);
            return true;
        } catch {
            // Denied by the browser: try the fallback below.
        }
    }

    return copyFallback(text);
}

document.addEventListener('click', async (event) => {
    const button = event.target.closest('[data-ow-copy]');
    if (!button) {
        return;
    }

    const copied = await copyText(button.dataset.owCopy);
    const label = copied ? button.dataset.owCopied : button.dataset.owCopyFailed;
    const icon = button.querySelector('.ti');
    button.title = label;
    button.setAttribute('aria-label', label);
    icon.className = `ti ti-${copied ? 'check' : 'x'}`;
    clearTimeout(button.owCopyTimer);
    button.owCopyTimer = setTimeout(() => {
        button.title = button.dataset.owCopyLabel;
        button.setAttribute('aria-label', button.dataset.owCopyLabel);
        icon.className = 'ti ti-copy';
    }, 1500);
});

// Ctrl+Enter (Cmd+Enter on a Mac) sends forms marked with
// data-ow-submit-shortcut, e.g. the SQL console. Plain JavaScript, because
// Alpine is only loaded on pages with a Livewire component.
document.addEventListener('keydown', (event) => {
    if (event.key !== 'Enter' || !(event.ctrlKey || event.metaKey)) {
        return;
    }
    const form = event.target.closest?.('form[data-ow-submit-shortcut]');
    if (form) {
        event.preventDefault();
        form.requestSubmit();
    }
});

// Logs open at their end, where the newest lines are (data-ow-scroll-end,
// e.g. website logs), also when Livewire puts them in after the page has
// loaded; each one only once, so reading further up is not interrupted.
const scrollToEnd = () => {
    document.querySelectorAll('[data-ow-scroll-end]:not([data-ow-scrolled])').forEach((element) => {
        element.scrollTop = element.scrollHeight;
        element.dataset.owScrolled = '1';
    });
};
scrollToEnd();
new MutationObserver(scrollToEnd).observe(document.body, { childList: true, subtree: true });

// The log of a running task (data-ow-follow) stays at its end while new
// lines come in, unless the reader scrolls up; scrolling back down to the
// end follows again. The state is a property of the element, which
// Livewire keeps when it updates the log every second.
const followLogs = () => {
    document.querySelectorAll('[data-ow-follow]').forEach((element) => {
        if (!element.owFollowWatched) {
            element.owFollowWatched = true;
            element.owFollow = true;
            element.addEventListener('scroll', () => {
                element.owFollow = element.scrollHeight - element.scrollTop - element.clientHeight < 40;
            }, { passive: true });
        }
        if (element.owFollow) {
            element.scrollTop = element.scrollHeight;
        }
    });
};
followLogs();
new MutationObserver(() => window.requestAnimationFrame(followLogs))
    .observe(document.body, { childList: true, subtree: true, characterData: true });

// Durations that keep running (data-ow-uptime="<ISO time>"), e.g. since
// when a Docker app runs (E-223): hh:mm:ss, from one day on with the days
// in front, as data-ow-uptime-days says (":days T :time").
const pad = (number) => String(number).padStart(2, '0');
const tickUptimes = () => {
    document.querySelectorAll('[data-ow-uptime]').forEach((element) => {
        const since = Date.parse(element.dataset.owUptime);
        if (Number.isNaN(since)) {
            return;
        }
        const seconds = Math.max(0, Math.floor((Date.now() - since) / 1000));
        const time = `${pad(Math.floor((seconds % 86400) / 3600))}:${pad(Math.floor((seconds % 3600) / 60))}:${pad(seconds % 60)}`;
        const days = Math.floor(seconds / 86400);
        element.textContent = days > 0
            ? (element.dataset.owUptimeDays ?? ':days d :time').replace(':days', String(days)).replace(':time', time)
            : time;
    });
};
tickUptimes();
window.setInterval(tickUptimes, 1000);

// Forms marked with data-ow-submit-on-change send themselves when a select
// changes, e.g. the log source; the button stays for keyboards and no JS.
document.querySelectorAll('form[data-ow-submit-on-change] select').forEach((select) => {
    select.addEventListener('change', () => select.form.requestSubmit());
});

// A select with data-ow-fill="<id>" writes its value into that field, e.g.
// the schedule presets for cron jobs; the field stays editable.
document.querySelectorAll('select[data-ow-fill]').forEach((select) => {
    select.addEventListener('change', () => {
        const target = document.getElementById(select.dataset.owFill);
        if (target && select.value !== '') {
            target.value = select.value;
            target.focus();
        }
    });
});

// Push messages on the notifications page (E-101).
import './push.js';

// Badge on the app icon (E-119): every page brings the current number of
// open alerts, so opening the panel corrects a badge that is out of date.
const openAlerts = document.querySelector('meta[name="ow-open-alerts"]');
if (openAlerts && 'setAppBadge' in navigator) {
    const count = Number.parseInt(openAlerts.content, 10);
    if (Number.isInteger(count) && count >= 0) {
        (count === 0 ? navigator.clearAppBadge() : navigator.setAppBadge(count)).catch(() => {});
    }
}

// Forms marked with data-ow-busy show that the panel is working once they
// are sent: the submit button turns into a spinner with the given text and
// cannot be pressed twice, and an optional [data-ow-busy-note] appears.
// Buttons with only an icon (.btn-icon) keep their size and show only the
// spinner; their title still says what they do.
const showBusy = (form) => {
    const button = form.querySelector('button[type="submit"]');
    if (button?.classList.contains('btn-icon')) {
        button.disabled = true;
        const spinner = document.createElement('span');
        spinner.className = 'spinner-border spinner-border-sm';
        spinner.setAttribute('role', 'status');
        button.replaceChildren(spinner);
    } else if (button) {
        button.disabled = true;
        // The spinner and text may be longer than the label: the button
        // grows instead of letting them run out of it (or out of the card).
        button.classList.add('text-nowrap', 'flex-shrink-0');
        const spinner = document.createElement('span');
        spinner.className = 'spinner-border spinner-border-sm me-2';
        spinner.setAttribute('role', 'status');
        button.replaceChildren(spinner, document.createTextNode(form.dataset.owBusy));
    }
    form.querySelector('[data-ow-busy-note]')?.classList.remove('d-none');
};

// A form is known by where it goes and by its hidden fields, so several
// forms to the same address (start, stop, a single container) stay apart.
const formKey = (form) => [
    form.getAttribute('action'),
    form.querySelector('input[name="_method"]')?.value ?? form.method,
    ...[...form.querySelectorAll('input[type="hidden"]')]
        .filter((input) => !['_token', '_method'].includes(input.name))
        .map((input) => `${input.name}=${input.value}`),
].join('|');
const PENDING = 'ow-pending-task';
const readPending = () => {
    try {
        return JSON.parse(sessionStorage.getItem(PENDING) ?? 'null');
    } catch {
        return null;
    }
};
const writePending = (value) => {
    try {
        if (value === null) {
            sessionStorage.removeItem(PENDING);
        } else {
            sessionStorage.setItem(PENDING, JSON.stringify(value));
        }
    } catch {
        // Private windows may refuse storage; the fallback line still shows.
    }
};

// Delegated, so forms that Livewire renders later work the same way. A form
// whose sending was stopped (e.g. by the browser's validation) stays as is.
document.addEventListener('submit', (event) => {
    const form = event.target;
    if (!(form instanceof HTMLFormElement) || !form.matches('[data-ow-busy]') || event.defaultPrevented) {
        return;
    }
    showBusy(form);
    writePending({ key: formKey(form), at: Date.now() });
});

// Server tasks (E-152): the page stays where it is. While the tasks of the
// page run, the button that started one keeps its spinner, also after the
// page loads again; a button for the running script (data-ow-task) when it
// was started elsewhere. Without either, a line above the content says what
// runs. The task watcher reloads the page when the tasks are done.
const watcher = document.querySelector('[data-ow-task-watcher]');
if (watcher) {
    const open = Number.parseInt(watcher.dataset.open ?? '0', 10);
    const pending = readPending();
    if (open === 0) {
        writePending(null);
    } else {
        const forms = [...document.querySelectorAll('form[data-ow-busy]')];
        const scripts = (watcher.dataset.scripts ?? '').split(' ').filter(Boolean);
        let busy = pending && Date.now() - pending.at < 6 * 3600 * 1000
            ? forms.filter((form) => formKey(form) === pending.key)
            : [];
        if (busy.length === 0) {
            busy = forms.filter((form) => (form.dataset.owTask ?? '').split(' ').some((script) => scripts.includes(script)));
        }
        busy.forEach(showBusy);
        if (busy.length === 0) {
            watcher.querySelector('[data-ow-task-fallback]')?.classList.remove('d-none');
        }
    }
}

// Livewire shows failed requests in a window. While a server script
// reloads nginx or PHP-FPM on the panel's own server, a single poll can
// get 502, 503 or 504 from nginx; the next poll works again, so these are
// not shown.
const quietGatewayErrors = () => window.Livewire.interceptRequest(({ onError, onFailure }) => {
    onError(({ response, preventDefault }) => {
        if ([502, 503, 504].includes(response.status)) {
            preventDefault();
        }
        // An expired session or form token after a long pause: load the
        // page again instead of Livewire's "page expired" window (E-256).
        if (response.status === 419) {
            preventDefault();
            resume(true);
        }
    });
    // No answer at all, e.g. a dead HTTP/3 connection: find a working one,
    // so the next click goes through (E-256).
    onFailure?.(() => resume(false));
});
if (window.Livewire) {
    quietGatewayErrors();
} else {
    document.addEventListener('livewire:init', quietGatewayErrors, { once: true });
}

// After a task on the panel's own server nginx may have been reloaded, which
// ends HTTP/3 connections. Safari then shows an error page for the next
// navigation instead of opening a new connection. So the task watcher asks
// the browser to load the page only once a request reaches the panel; a
// failed request makes the browser drop the dead connection (E-250).
window.addEventListener('ow-reload', async (event) => {
    const url = event.detail?.url ?? window.location.href;
    for (let attempt = 0; attempt < 5; attempt += 1) {
        try {
            await fetch(url, { method: 'HEAD', cache: 'no-store', credentials: 'same-origin', redirect: 'manual' });
            break;
        } catch {
            await new Promise((resolve) => setTimeout(resolve, 1000));
        }
    }
    window.location.assign(url);
});

// The folded search of the audit log puts the cursor into its field when it
// opens (E-252).
document.getElementById('audit-search')?.addEventListener('shown.bs.collapse', () => {
    document.getElementById('audit-q')?.focus();
});

// Coming back to the panel (E-256): a Home Screen app on iOS keeps its page
// while it is in the background, and its HTTP/3 connection may be dead by
// then; clicks then seem to do nothing. On return the panel is asked once
// with a short time limit until a request goes through, which makes the
// browser drop a dead connection. After a longer pause, or when the session
// has run out, the page loads again, unless something was typed into it.
const RESUME_PING_MS = 15 * 1000;
const RESUME_RELOAD_MS = 2 * 60 * 1000;
let hiddenAt = document.visibilityState === 'hidden' ? Date.now() : null;
let typed = false;
let resuming = null;

document.addEventListener('input', (event) => {
    if (event.target instanceof HTMLElement && event.target.closest('form')) {
        typed = true;
    }
}, true);
document.addEventListener('submit', () => {
    typed = false;
}, true);

async function reachPanel() {
    for (let attempt = 0; attempt < 5; attempt += 1) {
        const controller = new AbortController();
        const timer = setTimeout(() => controller.abort(), 5000);
        try {
            const response = await fetch(window.location.href, {
                method: 'HEAD', cache: 'no-store', credentials: 'same-origin', redirect: 'manual', signal: controller.signal,
            });
            // A redirect means the session ran out (to the sign-in page).
            return response.type === 'opaqueredirect' || response.status === 401 || response.status === 419 ? 'expired' : 'ok';
        } catch {
            await new Promise((resolve) => setTimeout(resolve, 1000));
        } finally {
            clearTimeout(timer);
        }
    }

    return 'unreachable';
}

function resume(reload) {
    resuming ??= (async () => {
        const state = await reachPanel();
        if (!typed && (reload || state !== 'ok')) {
            window.location.reload();
        }
    })().finally(() => {
        resuming = null;
    });

    return resuming;
}

document.addEventListener('visibilitychange', () => {
    if (document.visibilityState === 'hidden') {
        hiddenAt = Date.now();
        return;
    }
    const away = hiddenAt === null ? 0 : Date.now() - hiddenAt;
    hiddenAt = null;
    if (away >= RESUME_PING_MS) {
        resume(away >= RESUME_RELOAD_MS);
    }
});
// A page shown again from the back-forward cache.
window.addEventListener('pageshow', (event) => {
    if (event.persisted) {
        resume(true);
    }
});

// The reload button of the Home Screen app (E-256): first a working
// connection, then the page again.
document.querySelectorAll('[data-ow-reload]').forEach((button) => button.addEventListener('click', () => {
    typed = false;
    resume(true);
}));

// A link in the Home Screen app that does not start loading within four
// seconds most likely hangs on a dead connection: find a working one and
// follow the link again (E-256). Links that open elsewhere, downloads and
// clicks with a modifier key are left alone.
if (window.matchMedia('(display-mode: standalone)').matches || window.navigator.standalone === true) {
    let leaving = false;
    window.addEventListener('pagehide', () => {
        leaving = true;
    });
    window.addEventListener('beforeunload', () => {
        leaving = true;
    });
    document.addEventListener('click', (event) => {
        const link = event.target instanceof Element ? event.target.closest('a[href]') : null;
        if (!link || event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey
            || link.target || link.hasAttribute('download') || link.hasAttribute('wire:navigate')
            || link.hasAttribute('data-bs-toggle') || (link.getAttribute('href') ?? '').startsWith('#')) {
            return;
        }
        const url = new URL(link.href, window.location.href);
        const here = new URL(window.location.href);
        url.hash = '';
        here.hash = '';
        if (url.origin !== window.location.origin || url.href === here.href) {
            return;
        }
        leaving = false;
        setTimeout(async () => {
            if (leaving) {
                return;
            }
            await reachPanel();
            window.location.assign(url.href);
        }, 4000);
    });
}

// Terminal of the Mailcow update and restore (E-276), loaded only where one is.
const terminals = document.querySelectorAll('[data-ow-terminal]');
if (terminals.length > 0) {
    import('./terminal.js').then(({ start }) => start(terminals));
}
