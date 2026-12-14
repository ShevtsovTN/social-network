# Замер диалогов через HTTP: tarantool-control

- Хранилище: tarantool; режим WAL: write, memtx_memory: 805306368 байт; сообщений до замера: 2102954
- Прогрев 10s, замер 30s, k6 1.3.0 на хосте (--network host), стек bench
- Лимиты php: 2 CPU и 512 МБ на приложение, php-fpm static, 4 воркера

```
native-max-list-v32          rps=5168.1 requests=155088 dropped=0 failed=0.000% p50=5.2ms p95=10.4ms p99=14.6ms max=23.8ms
native-max-send-v32          rps=6734.6 requests=202061 dropped=0 failed=0.000% p50=4.0ms p95=5.8ms p99=17.9ms max=31.1ms
native-rate-s1600-l800       rps=2399.9 requests=72002 dropped=0 failed=0.000% p50=0.6ms p95=0.9ms p99=1.2ms max=8.1ms
native-rate-s2400-l1200      rps=3599.8 requests=108002 dropped=0 failed=0.000% p50=0.6ms p95=1.0ms p99=3.2ms max=16.6ms
symfony-max-list-v32         rps=2713.6 requests=81478 dropped=0 failed=0.000% p50=7.8ms p95=39.5ms p99=41.5ms max=44.9ms
symfony-max-send-v32         rps=2846.5 requests=85509 dropped=0 failed=0.000% p50=7.3ms p95=41.1ms p99=42.9ms max=46.8ms
symfony-rate-s1600-l800      rps=2399.9 requests=72003 dropped=0 failed=0.000% p50=0.9ms p95=1.3ms p99=3.0ms max=30.1ms
symfony-rate-s2400-l1200     rps=2859.3 requests=86804 dropped=21198 failed=0.000% p50=359.5ms p95=383.6ms p99=392.1ms max=399.6ms
```
