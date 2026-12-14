COMPOSE := docker compose

.DEFAULT_GOAL := help
.PHONY: help init up down debug-on debug-off build logs ps install test-core test-native test-symfony console bench-up bench-down bench-get compare reset-db seed monitoring-up monitoring-down repl-rebuild repl-failover repl-status repl-sync repl-async bench-write bench-search-queries bench-search bench-get-ids bench-read explain-feed bench-plot redis-cli redis-flush worker-restart worker-logs ws-restart ws-logs compare-infrastructure dialogs-psql dialogs-status dialogs-migrate seed-posts-file seed-feed reset-feed bench-feed-readers bench-feed bench-fanout seed-dialogs dialogs-rebuild dialogs-skew bench-dialog-users bench-dialog-reshard bench-dialog-scale bench-dialog-plot bench-realtime bench-dialog tarantool-console tarantool-status tarantool-test seed-dialogs-tarantool verify-dialogs-tarantool bench-dialog-storage tarantool-durability tarantool-restart tarantool-memory

help: ## Список команд
	@grep -E '^[a-zA-Z_-]+:.*?## ' $(MAKEFILE_LIST) | awk 'BEGIN {FS = ":.*?## "}; {printf "  %-12s %s\n", $$1, $$2}'

init: ## Создать .env из .env.example (если его ещё нет)
	@test -f .env || cp .env.example .env
	@echo ".env готов. Поменяйте пароли и секреты перед использованием."

up: ## Запустить стек в режиме разработки (bind mount, target dev)
	$(COMPOSE) up -d --build

down: ## Остановить стек
	$(COMPOSE) --profile reshard down

debug-on: ## Включить Xdebug (mode=debug), пересоздаёт php и nginx
	XDEBUG_MODE=debug $(COMPOSE) up -d --force-recreate --no-deps php-native php-symfony nginx-native nginx-symfony

debug-off: ## Выключить Xdebug (mode=off), пересоздаёт php и nginx
	XDEBUG_MODE=off $(COMPOSE) up -d --force-recreate --no-deps php-native php-symfony nginx-native nginx-symfony

build: ## Пересобрать образы
	$(COMPOSE) build

logs: ## Логи всех сервисов
	$(COMPOSE) logs -f --tail=100

ps: ## Состояние контейнеров
	$(COMPOSE) ps

install: ## composer install для core и обоих приложений
	$(COMPOSE) run --rm --no-deps -w /app/packages/core php-native composer install
	$(COMPOSE) run --rm --no-deps php-native composer install
	$(COMPOSE) run --rm --no-deps php-symfony composer install

test-core: ## Unit-тесты ядра
	$(COMPOSE) run --rm --no-deps -w /app/packages/core php-native vendor/bin/phpunit

test-native: ## Интеграционные тесты native (нужен запущенный postgres; RabbitMQ поднимается сам)
	$(COMPOSE) up -d --wait rabbitmq
	$(COMPOSE) run --rm php-native vendor/bin/phpunit

test-symfony: ## Интеграционные тесты symfony (нужен запущенный postgres; RabbitMQ поднимается сам)
	$(COMPOSE) up -d --wait rabbitmq
	$(COMPOSE) run --rm php-symfony vendor/bin/phpunit

console: ## Консоль Symfony от www-data: make console c="debug:router"
	$(COMPOSE) exec -u www-data php-symfony php bin/console $(c)

bench-up: ## Стек для замеров (target bench, без bind mount, без frontend)
	PHP_BUILD_TARGET=bench $(COMPOSE) -f docker-compose.yaml up -d --build --remove-orphans

bench-down: ## Остановить стек замеров
	PHP_BUILD_TARGET=bench $(COMPOSE) -f docker-compose.yaml --profile reshard down

bench-get: ## Замер GET /user/get/{id} в обоих приложениях (после make bench-up): make bench-get CONCURRENCY=32 DURATION=15
	./social-network-docker/bench/get.sh

bench-search-queries: ## Сгенерировать набор префиксов для замера поиска (search-queries.csv, нужна заполненная БД)
	./social-network-docker/bench/search-queries.sh

bench-search: ## Замер GET /user/search через k6 (после make bench-up и make seed): make bench-search PHASE=before|after
	PHASE=$(PHASE) ./social-network-docker/bench/search.sh

bench-get-ids: ## Выгрузить случайные id анкет для замера GET /user/get/{id} (get-ids.csv, нужна заполненная БД)
	./social-network-docker/bench/get-ids.sh

bench-read: ## Замер чтения (get и search, k6) для ДЗ «Репликация»: make bench-read PHASE=baseline|replicas [SCENARIOS="get search"] [LEVELS="1 10 100 1000"]
	PHASE=$(PHASE) ./social-network-docker/bench/read.sh

bench-feed-readers: ## Выгрузить читателей ленты с токенами для нагрузки (feed-readers.csv, нужна заполненная лента): make bench-feed-readers [READERS=100000]
	./social-network-docker/bench/feed-readers.sh

bench-feed: ## Замер ленты постов (k6): make bench-feed PHASE=имя [MODES="nocache cold warm post"] [LEVELS="1 10 50 100"] [DURATION=30s] (после make bench-up, make seed-feed и make bench-feed-readers)
	PHASE=$(PHASE) ./social-network-docker/bench/feed.sh

bench-fanout: ## Задержка fan-out: от создания поста до появления в ленте подписчика, малый/средний автор и «знаменитость»: make bench-fanout [PHASE=имя] [ITERATIONS=20]
	./social-network-docker/bench/fanout-latency.sh

explain-feed: ## EXPLAIN (ANALYZE, BUFFERS) запросов ленты на реплике в docs/homework-feed/explain/<PHASE>.txt: make explain-feed PHASE=before-indexes
	@test -n "$(PHASE)" || { echo "Укажите PHASE, например PHASE=before-indexes" >&2; exit 1; }
	mkdir -p docs/homework-feed/explain
	$(COMPOSE) exec -T postgres-replica-1 sh -c 'psql -X -q -U "$$POSTGRES_USER" -d "$$POSTGRES_DB" -f -' \
		< social-network-docker/bench/explain-feed.sql | tee docs/homework-feed/explain/$(PHASE).txt

bench-plot: ## Графики и таблицы по итогам bench-search в docs/homework-indexes/
	docker build -q -t social-network-bench-plot social-network-docker/bench/plot >/dev/null
	docker run --rm --user "$$(id -u):$$(id -g)" -v "$(CURDIR)/docs/homework-indexes":/report social-network-bench-plot /report

monitoring-up: ## Мониторинг: Prometheus, postgres_exporter, redis_exporter, cAdvisor, Grafana (профиль monitoring; Grafana :3000, Prometheus :9090)
	$(COMPOSE) -f docker-compose.yaml --profile monitoring up -d prometheus grafana cadvisor redis-exporter postgres-exporter-primary postgres-exporter-replica-1 postgres-exporter-replica-2

monitoring-down: ## Остановить и удалить контейнеры мониторинга (данные Prometheus и Grafana в томах остаются)
	$(COMPOSE) -f docker-compose.yaml --profile monitoring rm -sf prometheus grafana cadvisor redis-exporter postgres-exporter-primary postgres-exporter-replica-1 postgres-exporter-replica-2

repl-rebuild: ## Пересобрать кластер PostgreSQL с нуля (тома БД удаляются, данные заливаются заново): нужно перед каждым failover
	./social-network-docker/replication/rebuild.sh

repl-failover: ## Эксперимент с аварией мастера: make repl-failover MODE=async|sync [NETEM_DELAY=300ms] [DURATION=40] [KILL_AFTER=15]
	./social-network-docker/replication/failover-experiment.sh $(MODE)

repl-status: ## Состояние репликации: роли узлов, подключённые реплики, лаг
	./social-network-docker/replication/status.sh

repl-sync: ## Кворумная синхронная репликация: ANY 1 (replica1, replica2)
	./social-network-docker/replication/sync-mode.sh sync

repl-async: ## Вернуть асинхронную репликацию
	./social-network-docker/replication/sync-mode.sh async

bench-write: ## Нагрузка на запись (POST /user/register, k6): make bench-write PHASE=name [APP=native] [VUS=16] [DURATION=30s]
	PHASE=$(PHASE) ./social-network-docker/bench/write.sh

compare: ## Сверка ответов native и symfony на одинаковых запросах, включая друзей, посты и ленту (стек и воркеры должны быть подняты)
	docker run --rm --network host -v "$(CURDIR)/social-network-docker/compare":/compare:ro php:8.4.26-cli \
		php /compare/compare.php http://127.0.0.1:$${NATIVE_PORT:-8081} http://127.0.0.1:$${SYMFONY_PORT:-8082}

compare-infrastructure: ## Сверка Infrastructure ленты постов в native и symfony (копии должны совпадать, иначе замеры нечестны)
	./social-network-docker/compare/infrastructure.sh

seed: ## Заполнить пустую таблицу users миллионом анкет из db/seed/people.v2.csv (стек должен быть поднят)
	./db/seed/seed.sh

redis-cli: ## Консоль Redis внутри контейнера: make redis-cli c="INFO memory"
	$(COMPOSE) exec redis redis-cli $(c)

redis-flush: ## Сбросить весь Redis (ленты, тела постов, стримы): холодный кэш для замеров; ленты пересоберутся из БД
	$(COMPOSE) exec redis redis-cli FLUSHALL

worker-restart: ## Перезапустить воркеры ленты (после правок кода в dev воркер держит старый код в памяти)
	$(COMPOSE) restart worker-native worker-symfony

worker-logs: ## Логи воркеров ленты
	$(COMPOSE) logs -f --tail=100 worker-native worker-symfony

ws-restart: ## Перезапустить WebSocket-серверы (после правок кода в dev); число процессов: WS_REPLICAS в .env
	$(COMPOSE) restart ws-native ws-symfony

ws-logs: ## Логи WebSocket-серверов
	$(COMPOSE) logs -f --tail=100 ws-native ws-symfony

dialogs-psql: ## Консоль psql на координаторе кластера диалогов (Citus)
	$(COMPOSE) exec dialogs-coordinator sh -c 'psql -U "$$POSTGRES_USER" -d "$$POSTGRES_DB"'

dialogs-status: ## Кластер диалогов: узлы, число и размер шардов на каждом воркере
	$(COMPOSE) exec -T dialogs-coordinator sh -c 'psql -X -q -U "$$POSTGRES_USER" -d "$$POSTGRES_DB" -f -' \
		< social-network-docker/citus/status.sql

dialogs-migrate: ## Зарегистрировать воркеры и применить новые миграции из db/dialogs/migrations (при up выполняется само)
	$(COMPOSE) run --rm dialogs-init

seed-dialogs: ## Засеять диалоги: 2 млн сообщений с «Леди Гагой» и горячим диалогом (нужен make seed; добавляется к имеющимся)
	./db/dialogs/seed/seed-dialogs.sh

dialogs-rebuild: ## Кластер диалогов с нуля и новый сид: УДАЛЯЕТ все сообщения (нужно перед повторным решардингом)
	./social-network-docker/citus/rebuild.sh

dialogs-skew: ## Распределение сообщений по воркерам при ключах dialog_id и sender_id («эффект Леди Гаги»)
	./social-network-docker/bench/dialog-skew.sh

bench-dialog-users: ## Выгрузить пары участников с токенами для нагрузки на диалоги (dialog-users.csv, нужен make seed-dialogs)
	./social-network-docker/bench/dialog-users.sh

bench-dialog: ## Замер диалогов через HTTP (k6, оба приложения) для ДЗ «In-Memory СУБД»: make bench-dialog PHASE=citus [APPS="native symfony"] [MAX_LEVELS="8 32"] [RATES="200:100 400:200"] [DURATION=30s]
	PHASE=$(PHASE) ./social-network-docker/bench/dialog.sh

tarantool-console: ## Консоль Tarantool (control socket внутри контейнера, без пароля): make tarantool-console
	$(COMPOSE) exec tarantool console

tarantool-status: ## Tarantool: статус, режим WAL, память под данные, число сообщений
	@echo "return {status = box.info.status, wal_mode = box.cfg.wal_mode, memtx_memory = box.cfg.memtx_memory, messages = box.space.dialog_messages:count(), slab = box.slab.info()}" | $(COMPOSE) exec -T tarantool console

tarantool-test: ## Проверить UDF и права Tarantool (очищает space: только на стенде без засеянных данных)
	$(COMPOSE) exec -T tarantool sh -c 'unset TT_INSTANCE_NAME TT_APP_NAME TT_CONFIG TT_WAL_MODE TT_MEMTX_MEMORY; exec tarantool -' < social-network-docker/tarantool/test-udf.lua

seed-dialogs-tarantool: ## Скопировать сообщения диалогов из Citus в Tarantool (нужен make seed-dialogs; REPLACE=1 очищает space перед загрузкой)
	./db/dialogs/seed/seed-tarantool.sh

verify-dialogs-tarantool: ## Сверить копию в Tarantool с Citus: число, контрольная сумма, страницы 300 диалогов через UDF
	./db/dialogs/seed/verify-tarantool.sh

bench-dialog-storage: ## Замер хранилища диалогов в обход PHP: make bench-dialog-storage STORAGE=citus|tarantool PHASE=имя (pgbench для Citus, Lua-клиент для Tarantool)
	@if [ "$(STORAGE)" = "tarantool" ]; then PHASE=$(PHASE) ./social-network-docker/bench/dialog-storage-tarantool.sh; \
	else PHASE=$(PHASE) ./social-network-docker/bench/dialog-storage.sh; fi

tarantool-durability: ## Tarantool: kill -9 под нагрузкой на запись, потери подтверждённых сообщений и время восстановления (WAL write и fsync)
	./social-network-docker/bench/tarantool-durability.sh

tarantool-restart: ## Tarantool: перезапуск под HTTP-нагрузкой (ошибки по времени, потери): make tarantool-restart [APP=native]
	./social-network-docker/bench/tarantool-restart.sh

tarantool-memory: ## Tarantool: что происходит при исчерпании memtx_memory (одноразовый экземпляр на 32 МБ)
	./social-network-docker/bench/tarantool-memory.sh

bench-realtime: ## Замер обновления ленты по WebSocket (k6): make bench-realtime [PHASE=bench] [APPS="native symfony"] [LEVELS="соединения:процессы:постов-в-с ..."] (после make bench-up, make seed и make seed-feed)
	PHASE=$(PHASE) ./social-network-docker/bench/realtime.sh

bench-dialog-plot: ## График решардинга по итогам прогонов reshard и reshard-repeat в docs/homework-sharding/img/
	docker build -q -t social-network-bench-plot social-network-docker/bench/plot >/dev/null
	docker run --rm --user "$$(id -u):$$(id -g)" -v "$(CURDIR)/social-network-docker/bench/plot":/scripts:ro \
		-v "$(CURDIR)/docs/homework-sharding":/report --entrypoint python social-network-bench-plot /scripts/dialog.py /report

bench-dialog-reshard: ## Решардинг под нагрузкой k6: make bench-dialog-reshard [PHASE=reshard] [APP=native] [SEND_RPS=400] [LIST_RPS=200]
	./social-network-docker/bench/dialog-reshard.sh

bench-dialog-scale: ## Пропускная способность записи при 2, 3 и 4 воркерах (pgbench на отдельном одноразовом кластере)
	./social-network-docker/bench/dialog-scale.sh

seed-posts-file: ## Скачать posts.txt (тексты постов из ДЗ OTUS, около 6 МБ) в db/seed/ для make seed-feed (в git не хранится)
	curl -fsSL -o db/seed/posts.txt https://raw.githubusercontent.com/OtusTeam/highload/master/homework/posts.txt

seed-feed: ## Заполнить пустые friendships и posts (100 тыс. активных, около 2 млн друзей, 1 млн постов); нужны make seed и db/seed/posts.txt
	./db/seed/seed-feed.sh

reset-feed: ## Очистить friendships и posts и сбросить Redis (анкеты users остаются)
	$(COMPOSE) exec -T postgres sh -c 'psql -X -q -U "$$POSTGRES_USER" -d "$$POSTGRES_DB" -c "TRUNCATE friendships, posts"'
	$(COMPOSE) exec -T redis redis-cli FLUSHALL

reset-db: ## Остановить стек и удалить данные БД (миграции применятся заново при следующем up)
	$(COMPOSE) --profile reshard down -v