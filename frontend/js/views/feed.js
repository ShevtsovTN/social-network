import { ApiError } from '../api.js';
import { el } from '../dom.js';
import { createField, createSummary, describeSessionFailure, handleSubmit } from '../form.js';
import { openFeedChannel } from '../live.js';
import { getBackend, getSession } from '../session.js';

const PAGE_SIZE = 20;

/** Дальше этой позиции лента пуста по контракту. */
const FEED_CAPACITY = 1000;

function describeFeedFailure(error) {
    if (error instanceof ApiError && error.status === 400 && error.field === 'text') {
        return { text: 'Пост: от 1 до 2000 символов, без управляющих символов, кроме перевода строки.', detail: error.message };
    }

    return describeSessionFailure(error);
}

/** Форма нового поста. Свои посты в свою ленту не попадают: их видят друзья. */
function composer({ api, session, isCurrent }) {
    const fields = {
        text: createField('text', 'Новый пост', el('textarea', { rows: 3, maxlength: 2000, required: true })),
    };
    const summary = createSummary();
    const done = el('p', { class: 'muted', role: 'status', hidden: true });
    const button = el('button', { type: 'submit' }, 'Опубликовать');
    const form = el('form', { class: 'card form' },
        el('h2', {}, 'Написать пост'),
        fields.text.root,
        summary.root,
        el('div', { class: 'actions' }, button),
        done,
    );

    handleSubmit(form, button, { fields, summary, describe: describeFeedFailure }, async () => {
        done.hidden = true;
        await api.createPost(session.token, fields.text.control.value);

        if (isCurrent()) {
            fields.text.control.value = '';
            done.textContent = 'Опубликовано. Пост появится в лентах тех, кто добавил вас в друзья.';
            done.hidden = false;
        }
    });

    return form;
}

/** Лента постов друзей: страницы из GET /post/feed и новые посты из WebSocket-канала. */
function timeline({ api, session, isCurrent, onLeave }) {
    const live = el('p', { class: 'live', role: 'status', 'data-state': 'connecting' }, 'Подключение к обновлениям…');
    const note = el('div', { class: 'history-status muted', role: 'status' });
    const list = el('ol', { class: 'posts' });
    const more = el('button', { type: 'button', class: 'secondary', hidden: true, onclick: () => loadMore() }, 'Показать ещё');
    // id поста -> элемент списка: повторы из канала и из страниц отсеиваются по id.
    const shown = new Map();
    const authors = new Map();
    // Номер загрузки ленты с начала: ответы на запросы, начатые до «Обновить», отбрасываются.
    let generation = 0;
    // Была ли уже получена первая страница с начала этой загрузки.
    let loaded = false;

    function authorName(id) {
        if (!authors.has(id)) {
            // Имя только украшает пост: без него показывается id автора.
            authors.set(id, api.getUser(id).then((user) => `${user.firstName} ${user.lastName}`).catch(() => id));
        }

        return authors.get(id);
    }

    function item(post, fresh) {
        const author = el('a', { class: 'post-author', href: `#/user/${encodeURIComponent(post.authorUserId)}` }, post.authorUserId);
        const node = el('li', { class: fresh ? 'post fresh' : 'post', 'data-id': post.id },
            el('div', { class: 'post-head' }, author, fresh ? el('span', { class: 'post-badge' }, 'новое') : null),
            el('p', { class: 'post-text' }, post.text),
        );

        authorName(post.authorUserId).then((name) => {
            author.textContent = name;
        });
        shown.set(post.id, node);

        return node;
    }

    /** Строка под кнопкой «Обновить»; без содержимого она скрыта и не оставляет пустого места. */
    function showNote(...content) {
        note.replaceChildren(...content);
        note.hidden = content.length === 0;
    }

    function showState() {
        if (list.childElementCount === 0) {
            showNote('Лента пуста: добавьте кого-нибудь в друзья из анкеты, и здесь появятся посты.');
        } else {
            showNote();
        }
    }

    function reset() {
        shown.clear();
        list.replaceChildren();
        loaded = false;
    }

    function showFailure(error, retry) {
        const { text, detail } = describeFeedFailure(error);

        showNote(
            el('span', { class: 'summary', role: 'alert' }, text,
                detail === '' ? null : el('span', { class: 'detail' }, `Ответ сервера: ${detail}`)),
            el('button', { type: 'button', class: 'secondary', onclick: retry }, 'Повторить'),
        );
    }

    /**
     * Первая страница ленты. С replace список строится заново; без него страница вливается в показанное:
     * так посты, пришедшие по каналу раньше первой страницы, не пропадают, а после переподключения дочитываются пропущенные.
     */
    async function loadLatest({ replace }) {
        const thisGeneration = replace ? ++generation : generation;

        try {
            const page = await api.getFeed(session.token, { offset: 0, limit: PAGE_SIZE });

            if (!isCurrent() || thisGeneration !== generation) {
                return;
            }

            // Если с показанным нет ничего общего, пропущено больше страницы: продолжать старый список нельзя.
            const gap = loaded && page.length === PAGE_SIZE && !page.some((post) => shown.has(post.id));

            if (replace || gap) {
                reset();
            }

            const catchingUp = loaded;

            if (!loaded) {
                loaded = true;
                more.hidden = page.length < PAGE_SIZE;
            }

            // С конца страницы: каждый новый пост встаёт перед своим более старым соседом.
            let older = null;

            for (const post of [...page].reverse()) {
                let node = shown.get(post.id);

                if (node === undefined) {
                    node = item(post, catchingUp && older !== null);

                    if (older === null) {
                        list.append(node);
                    } else {
                        older.before(node);
                    }
                }

                older = node;
            }

            showState();
        } catch (error) {
            if (isCurrent() && thisGeneration === generation) {
                showFailure(error, () => loadLatest({ replace: true }));
            }
        }
    }

    async function loadMore() {
        const thisGeneration = generation;
        more.disabled = true;

        try {
            const page = await api.getFeed(session.token, { offset: list.childElementCount, limit: PAGE_SIZE });

            if (!isCurrent() || thisGeneration !== generation) {
                return;
            }

            for (const post of page) {
                if (!shown.has(post.id)) {
                    list.append(item(post, false));
                }
            }

            more.hidden = page.length < PAGE_SIZE || list.childElementCount >= FEED_CAPACITY;
            showState();
        } catch (error) {
            if (isCurrent() && thisGeneration === generation) {
                showFailure(error, loadMore);
            }
        } finally {
            more.disabled = false;
        }
    }

    const channel = openFeedChannel({
        backend: getBackend(),
        token: session.token,
        onOpen() {
            live.dataset.state = 'online';
            live.textContent = 'Новые посты друзей появляются сами.';
            // Всё, что вышло, пока соединения не было, берётся из ленты.
            loadLatest({ replace: false });
        },
        onPost(post) {
            if (!shown.has(post.id)) {
                list.prepend(item(post, true));
                showState();
            }
        },
        onRetry({ seconds, wasOpen }) {
            live.dataset.state = 'offline';
            live.textContent = wasOpen
                ? `Соединение прервано. Повтор через ${seconds} с.`
                : `Не удалось подключиться (сервер недоступен, сессия недействительна или открыто 5 соединений). Повтор через ${seconds} с.`;
        },
    });

    onLeave(() => channel.close());
    showNote('Загрузка…');
    loadLatest({ replace: false });

    return el('section', { class: 'card' },
        el('h2', {}, 'Лента друзей'),
        live,
        el('div', { class: 'actions' },
            el('button', { type: 'button', class: 'secondary', onclick: () => loadLatest({ replace: true }) }, 'Обновить'),
        ),
        note,
        list,
        el('div', { class: 'actions' }, more),
    );
}

export function renderFeed({ api, isCurrent, onLeave }) {
    const session = getSession();

    if (session === null) {
        return el('section', { class: 'card' },
            el('h2', {}, 'Лента'),
            el('p', {}, 'Чтобы читать ленту и писать посты, войдите.'),
            el('a', { class: 'button', href: '#/login' }, 'Войти'),
        );
    }

    return el('div', {},
        composer({ api, session, isCurrent }),
        timeline({ api, session, isCurrent, onLeave }),
    );
}
