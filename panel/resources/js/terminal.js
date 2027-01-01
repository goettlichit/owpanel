// Terminal of a server task that asks questions: Mailcow's update and
// restore (E-276). xterm.js draws it. New output is fetched every second;
// what is typed stays here until Enter and then goes out as one line. It is
// bound to the running program: there is no shell behind it.
import { Terminal } from '@xterm/xterm';
import '@xterm/xterm/css/xterm.css';

// As wide as the terminal on the server (OWP_MAILCOW_COLUMNS in
// server/lib/mailcow.sh), so lines break where the program expects it.
const COLUMNS = 120;
const ROWS = 28;
const MAX_ANSWER = 200;
const POLL_MS = 1000;
// For a moment after an answer: what follows should show soon.
const POLL_FAST_MS = 400;
const FAST_FOR_MS = 8000;
const CONFIRM_MS = 5000;

const THEME = {
    background: '#0f172a',
    foreground: '#e2e8f0',
    cursor: '#e2e8f0',
    cursorAccent: '#0f172a',
    selectionBackground: '#475569',
    // Brighter than the defaults, which are hard to read on this background.
    red: '#f87171',
    green: '#4ade80',
    yellow: '#facc15',
    blue: '#60a5fa',
    magenta: '#e879f9',
    cyan: '#22d3ee',
    brightBlack: '#94a3b8',
    brightRed: '#fca5a5',
    brightGreen: '#86efac',
    brightYellow: '#fde047',
    brightBlue: '#93c5fd',
    brightMagenta: '#f0abfc',
    brightCyan: '#67e8f9',
};

const wait = (ms) => new Promise((resolve) => setTimeout(resolve, ms));

class TaskTerminal {
    constructor(root) {
        this.root = root;
        this.url = root.dataset.url;
        this.answerUrl = root.dataset.answerUrl ?? null;
        this.texts = JSON.parse(root.dataset.texts);
        this.statusLine = root.querySelector('[data-ow-terminal-status]');
        this.screen = root.querySelector('[data-ow-screen]');
        this.next = 0;
        this.typed = '';
        this.sending = false;
        this.fastUntil = 0;
        this.confirmUntil = 0;

        this.terminal = new Terminal({
            cols: COLUMNS,
            rows: ROWS,
            scrollback: 20000,
            // Older logs hold plain line breaks.
            convertEol: true,
            cursorBlink: this.answerUrl !== null,
            disableStdin: this.answerUrl === null,
            fontFamily: 'ui-monospace, SFMono-Regular, Menlo, Consolas, "Liberation Mono", monospace',
            fontSize: 13,
            theme: THEME,
            // Links in the output are text: they come from the server.
            linkHandler: { activate() {} },
        });
        this.terminal.open(this.screen);
        // Lets a typed line be taken back over the edge of the window.
        this.terminal.write('\x1b[?45h');
        this.terminal.attachCustomKeyEventHandler((event) => this.key(event));
        this.terminal.onData((data) => this.input(data));
        root.querySelectorAll('[data-ow-key]').forEach((button) => button.addEventListener('click', () => {
            if (this.answerUrl && !this.sending && !this.sent) {
                this.replaceTyped(button.dataset.owKey);
                this.send();
            }
        }));
        root.querySelector('[data-ow-interrupt]')?.addEventListener('click', () => this.interrupt());

        this.fit();
        new ResizeObserver(() => this.fit()).observe(root);
        this.status(this.answerUrl ? 'ready' : 'watching');
        if (this.answerUrl) {
            this.terminal.focus();
        }
        this.follow();
    }

    // The number of columns is fixed, so the letters follow the window. Below
    // a readable size it scrolls sideways.
    fit() {
        const width = this.screen.clientWidth - 24;
        const screen = this.screen.querySelector('.xterm-screen');
        if (width <= 0 || !screen?.clientWidth) {
            return;
        }
        const perPoint = screen.clientWidth / this.terminal.options.fontSize;
        const size = Math.max(10, Math.min(15, Math.floor((width / perPoint) * 2) / 2));
        if (size !== this.terminal.options.fontSize) {
            this.terminal.options.fontSize = size;
        }
    }

    status(name, text = null) {
        this.statusLine.textContent = text ?? this.texts[name];
        this.statusLine.classList.toggle('text-danger', ['failed', 'offline', 'confirm'].includes(name));
    }

    async follow() {
        for (;;) {
            try {
                const response = await fetch(`${this.url}?from=${this.next}`, { headers: { Accept: 'application/json' } });
                // Signed out or gone: the page itself tells, asking on is no use.
                if ([401, 403, 404, 419].includes(response.status)) {
                    return;
                }
                if (!response.ok) {
                    throw new Error(String(response.status));
                }
                const answer = await response.json();
                if (this.offline) {
                    this.offline = false;
                    this.status(this.answerUrl ? 'ready' : 'watching');
                }
                this.show(answer.data);
                this.next = answer.next;
                if (answer.finished) {
                    this.finish();

                    return;
                }
            } catch {
                this.offline = true;
                this.status('offline');
            }
            await wait(Date.now() < this.fastUntil ? POLL_FAST_MS : POLL_MS);
        }
    }

    // What is typed is not part of the output. It is taken away before new
    // output and put back after it; a sent line the server shows itself.
    show(data) {
        if (data === '') {
            return;
        }
        const keep = this.sent ? '' : this.typed;
        this.replaceTyped('');
        this.sent = false;
        this.terminal.write(data);
        this.replaceTyped(keep);
    }

    replaceTyped(text) {
        this.terminal.write('\b \b'.repeat(this.typed.length) + text);
        this.typed = text;
    }

    key(event) {
        if (event.type !== 'keydown' || event.key.toLowerCase() !== 'c' || !event.ctrlKey || event.altKey || event.metaKey) {
            return true;
        }
        // With a selection Ctrl+C copies, as in other windows.
        if (this.terminal.hasSelection()) {
            return false;
        }
        event.preventDefault();
        this.interrupt();

        return false;
    }

    input(data) {
        if (!this.answerUrl || this.sending || this.sent) {
            return;
        }
        // Arrow and function keys have no meaning for a line.
        if (data.startsWith('\x1b') && !data.startsWith('\x1b[200~')) {
            return;
        }
        for (const character of data.replace(/\x1b\[20[01]~/g, '')) {
            if (character === '\r' || character === '\n') {
                // Of pasted text only the first line.
                this.send();

                return;
            }
            if (character === '\x7f' || character === '\b') {
                if (this.typed !== '') {
                    this.terminal.write('\b \b');
                    this.typed = this.typed.slice(0, -1);
                }
            } else if (character === '\x15') {
                this.replaceTyped('');
            } else if (/^[\x20-\x7e]$/.test(character) && this.typed.length < MAX_ANSWER) {
                this.terminal.write(character);
                this.typed += character;
            }
        }
    }

    async send() {
        if (!this.answerUrl || this.sending || this.sent) {
            return;
        }
        // Stays visible until the server shows the line itself.
        this.sent = true;
        if (!(await this.post({ answer: this.typed }))) {
            this.sent = false;

            return;
        }
        this.status('ready');
        // A program that hides its input shows nothing back.
        setTimeout(() => {
            if (this.sent) {
                this.sent = false;
                this.replaceTyped('');
            }
        }, 4000);
    }

    async interrupt() {
        if (!this.answerUrl || this.sending) {
            return;
        }
        if (Date.now() > this.confirmUntil) {
            this.confirmUntil = Date.now() + CONFIRM_MS;
            this.status('confirm');
            setTimeout(() => {
                if (this.confirmUntil && Date.now() >= this.confirmUntil && !this.finished) {
                    this.confirmUntil = 0;
                    this.status('ready');
                }
            }, CONFIRM_MS + 50);

            return;
        }
        this.confirmUntil = 0;
        if (await this.post({ interrupt: true })) {
            this.status('interrupted');
        }
    }

    async post(body) {
        this.sending = true;
        this.status('sending');
        try {
            const response = await fetch(this.answerUrl, {
                method: 'POST',
                headers: { Accept: 'application/json', 'Content-Type': 'application/json', 'X-CSRF-TOKEN': this.root.dataset.token },
                body: JSON.stringify(body),
            });
            if (!response.ok) {
                const message = (await response.json().catch(() => null))?.message;
                this.status('failed', typeof message === 'string' && message !== '' ? message : null);

                return false;
            }
            this.fastUntil = Date.now() + FAST_FOR_MS;

            return true;
        } catch {
            this.status('failed');

            return false;
        } finally {
            this.sending = false;
        }
    }

    finish() {
        this.finished = true;
        this.sent = false;
        this.replaceTyped('');
        this.answerUrl = null;
        this.terminal.options.disableStdin = true;
        this.terminal.options.cursorBlink = false;
        this.terminal.write('\x1b[?25l');
        this.root.querySelector('[data-ow-terminal-keys]')?.remove();
        this.status('finished');
    }
}

export function start(elements) {
    elements.forEach((element) => new TaskTerminal(element));
}
