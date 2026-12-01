// Нагрузка на канал /post/feed/posted (ДЗ «Онлайн-обновление ленты») для k6. Запускается из realtime.sh, который готовит
// realtime-data.json: авторов, слушателей с токенами и «знаменитость».
// Режимы (MODE):
//   fill      — по разу GET /post/feed от первых CONNECTIONS слушателей: их ленты материализуются в Redis, как у клиентов;
//   load      — CONNECTIONS соединений (слушатель i читает автора i % число авторов) и RATE постов в секунду в течение
//               DURATION секунд; задержка — от отправки POST /post/create до сообщения в соединении;
//   celebrity — пост «знаменитости» и сразу за ним пост обычного автора, ITERATIONS раз: сколько ждёт читатель обычного
//               автора и последний подписчик знаменитости.
// Часы отправителя и получателей общие (один процесс k6), поэтому время отправки передаётся прямо в тексте поста.
import http from 'k6/http';
import exec from 'k6/execution';
import { check, sleep } from 'k6';
import { Counter, Trend } from 'k6/metrics';
import { SharedArray } from 'k6/data';
import { WebSocket } from 'k6/experimental/websockets';

const data = new SharedArray('realtime', () => [JSON.parse(open('./realtime-data.json'))]);

const MODE = __ENV.MODE;
const BASE_URL = __ENV.BASE_URL;
const SOCKET_URL = `${BASE_URL.replace(/^http/, 'ws')}/post/feed/posted`;
const CONNECTIONS = Number(__ENV.CONNECTIONS || 100);
const RATE = Number(__ENV.RATE || 10);
const DURATION = Number(__ENV.DURATION || 30);
const ITERATIONS = Number(__ENV.ITERATIONS || 20);
// Секунды на открытие соединений до первого поста и на доставку после последнего.
const RAMP = Number(__ENV.RAMP || 10);
const DRAIN = 5;
const LISTENER_VUS = 10;

const delivery = new Trend('delivery_ms', true);
const ordinaryDelivery = new Trend('ordinary_ms', true);
const celebrityDelivery = new Trend('celebrity_ms', true);
const opened = new Counter('connections_opened');
const rejected = new Counter('connections_rejected');
const dropped = new Counter('connections_dropped');
const published = new Counter('posts_published');
const delivered = new Counter('messages_delivered');

const celebritySeconds = ITERATIONS * 1.8 + 5;

const scenarios = {
    fill: {
        fill: { executor: 'shared-iterations', exec: 'fill', vus: 20, iterations: CONNECTIONS, maxDuration: '10m' },
    },
    load: {
        listeners: {
            executor: 'per-vu-iterations', exec: 'listen', vus: LISTENER_VUS, iterations: 1,
            maxDuration: `${RAMP + DURATION + DRAIN + 30}s`,
        },
        publisher: {
            executor: 'constant-arrival-rate', exec: 'publish', rate: RATE, timeUnit: '1s', duration: `${DURATION}s`,
            startTime: `${RAMP}s`, preAllocatedVUs: 50, maxVUs: 200,
        },
    },
    celebrity: {
        listeners: {
            executor: 'per-vu-iterations', exec: 'listenToBoth', vus: 1, iterations: 1,
            maxDuration: `${RAMP + celebritySeconds + 60}s`,
        },
        publisher: {
            executor: 'per-vu-iterations', exec: 'publishBoth', vus: 1, iterations: 1, startTime: `${RAMP}s`,
            maxDuration: `${celebritySeconds + 60}s`,
        },
    },
};

if (!(MODE in scenarios)) {
    throw new Error('MODE должен быть fill, load или celebrity');
}

export const options = {
    scenarios: scenarios[MODE],
    summaryTrendStats: ['avg', 'min', 'med', 'p(95)', 'p(99)', 'max', 'count'],
};

function authorization(token) {
    return { headers: { Authorization: `Bearer ${token}`, 'Content-Type': 'application/json' } };
}

/** Открывает соединение и держит его seconds секунд; onPost получает текст каждого пришедшего поста. */
function connect(token, seconds, onPost) {
    const socket = new WebSocket(SOCKET_URL, null, { headers: { Authorization: `Bearer ${token}` } });
    let open = false;
    let closing = false;

    socket.onopen = () => {
        open = true;
        opened.add(1);
    };
    socket.onmessage = (event) => onPost(JSON.parse(event.data).postText);
    socket.onerror = () => {
        if (!open) {
            rejected.add(1);
        }
    };
    socket.onclose = () => {
        if (open && !closing) {
            dropped.add(1);
        }
    };
    setTimeout(() => {
        closing = true;
        socket.close();
    }, seconds * 1000);
}

/** Тексты постов замера: «bench-realtime <вид> <время отправки в мс>». */
function sentAt(text) {
    const match = /^bench-realtime (\w+) (\d+)$/.exec(text);

    return match === null ? null : { kind: match[1], at: Number(match[2]) };
}

function createPost(author, kind) {
    const response = http.post(`${BASE_URL}/post/create`, JSON.stringify({ text: `bench-realtime ${kind} ${Date.now()}` }), authorization(author.token));
    check(response, { 'post created': (r) => r.status === 201 });

    if (response.status === 201) {
        published.add(1);
    }

    return response.status === 201 ? response.json('id') : null;
}

export function fill() {
    const listener = data[0].listeners[exec.scenario.iterationInTest];
    const response = http.get(`${BASE_URL}/post/feed?limit=10`, authorization(listener.token));
    check(response, { 'feed read': (r) => r.status === 200 });
}

export function listen() {
    const shard = exec.scenario.iterationInTest;

    for (let index = shard; index < CONNECTIONS; index += LISTENER_VUS) {
        connect(data[0].listeners[index].token, RAMP + DURATION + DRAIN, (text) => {
            const post = sentAt(text);

            if (post !== null) {
                delivery.add(Date.now() - post.at);
                delivered.add(1);
            }
        });
    }
}

export function publish() {
    const authors = data[0].authors;
    createPost(authors[exec.scenario.iterationInTest % authors.length], 'load');
}

export function listenToBoth() {
    const receive = (expected, trend) => (text) => {
        const post = sentAt(text);

        if (post !== null && post.kind === expected) {
            trend.add(Date.now() - post.at);
        }
    };

    connect(data[0].listeners[0].token, RAMP + celebritySeconds, receive('ordinary', ordinaryDelivery));
    connect(data[0].celebrity.lastFollowerToken, RAMP + celebritySeconds, receive('celebrity', celebrityDelivery));
}

export function publishBoth() {
    for (let iteration = 0; iteration < ITERATIONS; iteration++) {
        const popular = createPost(data[0].celebrity, 'celebrity');
        createPost(data[0].authors[0], 'ordinary');
        sleep(1);

        // Удаление сразу убирает пост из лент подписчиков; пауза, чтобы воркер успел до следующего круга.
        if (popular !== null) {
            http.put(`${BASE_URL}/post/delete/${popular}`, null, authorization(data[0].celebrity.token));
        }
        sleep(0.8);
    }
}

export function handleSummary(summary) {
    const count = (name) => summary.metrics[name]?.values.count ?? 0;
    const trend = (name) => {
        const values = summary.metrics[name]?.values;

        return values === undefined
            ? ['', '', '', '']
            : [values.med, values['p(95)'], values['p(99)'], values.max].map((value) => Math.round(value));
    };
    let line = '';

    if (MODE === 'load') {
        // Пост уходит читателям своего автора; слушатели поделены между авторами поровну.
        const expected = Math.round((count('posts_published') * count('connections_opened')) / data[0].authors.length);
        line = [CONNECTIONS, count('connections_opened'), count('connections_rejected'), count('connections_dropped'),
            count('posts_published'), count('messages_delivered'), expected, ...trend('delivery_ms')].join(',');
    } else if (MODE === 'celebrity') {
        line = [count('connections_opened'), count('posts_published'), summary.metrics.ordinary_ms?.values.count ?? 0,
            ...trend('ordinary_ms'), summary.metrics.celebrity_ms?.values.count ?? 0, ...trend('celebrity_ms')].join(',');
    } else {
        line = `${count('iterations')},${summary.metrics.checks?.values.fails ?? 0}`;
    }

    const output = { stdout: `${line}\n` };

    if (__ENV.SUMMARY) {
        output[__ENV.SUMMARY] = JSON.stringify(summary, null, 2);
    }

    return output;
}
