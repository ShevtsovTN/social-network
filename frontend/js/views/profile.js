import { el } from '../dom.js';
import { getSession } from '../session.js';
import { GENDER_LABELS, describeFailure, describeSessionFailure } from '../form.js';

/**
 * Действия с чужой анкетой. Написать можно и без входа (экран диалога сам предложит войти), друзья — только вошедшему.
 * Список друзей контракт не отдаёт, поэтому доступны обе кнопки: повторное добавление и удаление безвредны.
 */
function userActions(api, user) {
    const session = getSession();

    if (session?.userId.toLowerCase() === user.id) {
        return null;
    }

    const status = el('p', { class: 'muted', role: 'status', hidden: true });

    function friendButton(label, done, action) {
        const button = el('button', { type: 'button', class: 'secondary' }, label);

        button.addEventListener('click', async () => {
            button.disabled = true;
            status.hidden = true;

            try {
                await action(session.token, user.id);
                status.textContent = done;
            } catch (error) {
                const { text, detail } = describeSessionFailure(error);
                status.textContent = detail === '' ? text : `${text} Ответ сервера: ${detail}`;
            } finally {
                status.hidden = false;
                button.disabled = false;
            }
        });

        return button;
    }

    return el('div', {},
        el('div', { class: 'actions' },
            el('a', { class: 'button', href: `#/dialog/${encodeURIComponent(user.id)}` }, 'Написать'),
            session === null ? null : friendButton('Добавить в друзья', 'Добавлен в друзья: посты появятся в вашей ленте.', api.setFriend),
            session === null ? null : friendButton('Убрать из друзей', 'Убран из друзей.', api.deleteFriend),
        ),
        status,
    );
}

function userCard(api, user) {
    const interests = user.interests.length === 0
        ? '—'
        : el('ul', {}, user.interests.map((interest) => el('li', {}, interest)));

    return el('section', { class: 'card' },
        el('h2', {}, `${user.firstName} ${user.lastName}`),
        el('dl', { class: 'profile' },
            el('dt', {}, 'Дата рождения'), el('dd', {}, user.birthDate),
            el('dt', {}, 'Пол'), el('dd', {}, GENDER_LABELS[user.gender] ?? user.gender),
            el('dt', {}, 'Город'), el('dd', {}, user.city),
            el('dt', {}, 'Интересы'), el('dd', {}, interests),
            el('dt', {}, 'ID'), el('dd', {}, user.id),
        ),
        userActions(api, user),
    );
}

function failureBox(error) {
    const { text, detail } = describeFailure(error);

    return el('div', { class: 'summary', role: 'alert' }, text,
        detail === '' ? null : el('span', { class: 'detail' }, `Ответ сервера: ${detail}`));
}

export function renderProfile({ api, params, navigate, isCurrent }) {
    const requestedId = params[0] ?? '';
    const input = el('input', { type: 'text', required: true, placeholder: 'UUID пользователя', autocomplete: 'off', spellcheck: 'false', value: requestedId });
    const output = el('div');
    let latestLoad = 0;

    async function load(id) {
        const thisLoad = ++latestLoad;
        output.replaceChildren(el('p', { class: 'muted' }, 'Загрузка…'));

        try {
            const user = await api.getUser(id);

            if (isCurrent() && thisLoad === latestLoad) {
                output.replaceChildren(userCard(api, user));
            }
        } catch (error) {
            if (isCurrent() && thisLoad === latestLoad) {
                output.replaceChildren(failureBox(error));
            }
        }
    }

    const form = el('form', { class: 'card lookup' },
        el('label', { class: 'field' }, el('span', { class: 'field-label' }, 'Идентификатор пользователя'), input),
        el('button', { type: 'submit' }, 'Показать'),
    );

    form.addEventListener('submit', (event) => {
        event.preventDefault();
        const id = input.value.trim();

        if (id === '') {
            return;
        }

        // Тот же адрес не вызовет hashchange, поэтому перезагружаем вручную.
        if (id === requestedId) {
            load(id);
        } else {
            navigate(`#/user/${encodeURIComponent(id)}`);
        }
    });

    if (requestedId !== '') {
        load(requestedId);
    }

    return el('div', {}, form, output);
}
