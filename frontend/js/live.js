/**
 * Клиент асинхронного контракта docs/asyncapi.json: канал /post/feed/posted с новыми постами друзей.
 * Браузерный WebSocket не задаёт заголовок Authorization, поэтому токен уходит подпротоколами ['bearer', token].
 * Статус отказа при подключении (401, 429, 503) браузер не показывает: любая неудача выглядит как обрыв,
 * и клиент переподключается с растущей паузой.
 */
const FIRST_DELAY = 1000;
const MAX_DELAY = 30000;

export function openFeedChannel({ backend, token, onOpen, onPost, onRetry }) {
    const url = `${location.protocol === 'https:' ? 'wss' : 'ws'}://${location.host}/api/${backend}/post/feed/posted`;
    let socket;
    let timer;
    let delay = FIRST_DELAY;
    let closed = false;

    function connect() {
        let opened = false;

        socket = new WebSocket(url, ['bearer', token]);

        socket.addEventListener('open', () => {
            if (closed) {
                return;
            }

            opened = true;
            delay = FIRST_DELAY;
            onOpen();
        });

        socket.addEventListener('message', (event) => {
            if (closed) {
                return;
            }

            let message;

            try {
                message = JSON.parse(event.data);
            } catch {
                console.error('Сообщение канала не разобрано как JSON.');

                return;
            }

            // Имена полей из спецификации OTUS: author_user_id в snake_case рядом с postId и postText.
            onPost({ id: message.postId, text: message.postText, authorUserId: message.author_user_id });
        });

        socket.addEventListener('close', () => {
            if (closed) {
                return;
            }

            // Случайная добавка разводит во времени клиентов, отключённых одновременно (перезапуск сервера).
            const wait = delay + Math.random() * delay * 0.3;
            delay = Math.min(delay * 2, MAX_DELAY);
            onRetry({ seconds: Math.ceil(wait / 1000), wasOpen: opened });
            timer = setTimeout(connect, wait);
        });
    }

    connect();

    return {
        close() {
            closed = true;
            clearTimeout(timer);
            socket.close(1000);
        },
    };
}
