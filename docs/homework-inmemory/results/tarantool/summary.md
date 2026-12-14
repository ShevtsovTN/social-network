# Замер диалогов через HTTP: tarantool

- Хранилище: tarantool; режим WAL: write, memtx_memory: 805306368 байт; сообщений до замера: 2102954
- Прогрев 10s, замер 30s, k6 1.3.0 на хосте (--network host), стек bench
- Лимиты php: 2 CPU и 512 МБ на приложение, php-fpm static, 4 воркера

```
native-max-list-v32          rps=4950.1 requests=148529 dropped=0 failed=0.000% p50=5.7ms p95=10.2ms p99=11.6ms max=34.8ms
native-max-list-v8           rps=5114.0 requests=153429 dropped=0 failed=0.000% p50=1.3ms p95=2.6ms p99=3.1ms max=25.0ms
native-max-send-v32          rps=6774.0 requests=203246 dropped=0 failed=0.000% p50=4.1ms p95=5.6ms p99=17.2ms max=21.3ms
native-max-send-v8           rps=6817.9 requests=204544 dropped=0 failed=0.000% p50=1.0ms p95=1.2ms p99=10.1ms max=17.0ms
native-rate-s1600-l800       rps=2399.4 requests=72002 dropped=0 failed=0.000% p50=0.6ms p95=0.9ms p99=1.4ms max=9.7ms
native-rate-s200-l100        rps=300.0 requests=9002 dropped=0 failed=0.000% p50=0.8ms p95=1.2ms p99=1.4ms max=2.8ms
native-rate-s2400-l1200      rps=3599.9 requests=108002 dropped=0 failed=0.000% p50=0.6ms p95=1.1ms p99=3.3ms max=13.4ms
native-rate-s400-l200        rps=600.0 requests=18002 dropped=0 failed=0.000% p50=0.7ms p95=1.1ms p99=1.3ms max=5.4ms
native-rate-s800-l400        rps=1199.9 requests=36001 dropped=0 failed=0.000% p50=0.7ms p95=1.0ms p99=1.3ms max=6.9ms
symfony-max-list-v32         rps=2712.3 requests=81445 dropped=0 failed=0.000% p50=8.2ms p95=36.0ms p99=38.2ms max=41.2ms
symfony-max-list-v8          rps=2732.9 requests=81993 dropped=0 failed=0.000% p50=1.9ms p95=3.2ms p99=30.9ms max=36.8ms
symfony-max-send-v32         rps=3028.7 requests=90881 dropped=0 failed=0.000% p50=6.9ms p95=40.4ms p99=41.9ms max=44.0ms
symfony-max-send-v8          rps=3097.2 requests=92920 dropped=0 failed=0.000% p50=1.6ms p95=2.0ms p99=35.5ms max=39.4ms
symfony-rate-s1600-l800      rps=2399.9 requests=72001 dropped=0 failed=0.000% p50=1.0ms p95=1.4ms p99=3.4ms max=15.8ms
symfony-rate-s200-l100       rps=300.0 requests=9002 dropped=0 failed=0.000% p50=1.1ms p95=1.5ms p99=1.9ms max=4.7ms
symfony-rate-s2400-l1200     rps=2875.6 requests=87246 dropped=20757 failed=0.000% p50=356.2ms p95=374.3ms p99=383.2ms max=395.1ms
symfony-rate-s400-l200       rps=600.0 requests=18002 dropped=0 failed=0.000% p50=1.1ms p95=1.5ms p99=1.8ms max=5.2ms
symfony-rate-s800-l400       rps=1200.0 requests=36002 dropped=0 failed=0.000% p50=1.1ms p95=1.4ms p99=1.8ms max=8.0ms
```
