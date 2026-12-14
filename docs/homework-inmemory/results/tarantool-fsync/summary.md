# Замер диалогов через HTTP: tarantool-fsync

- Хранилище: tarantool; режим WAL: fsync, memtx_memory: 805306368 байт; сообщений до замера: 2102954
- Прогрев 10s, замер 30s, k6 1.3.0 на хосте (--network host), стек bench
- Лимиты php: 2 CPU и 512 МБ на приложение, php-fpm static, 4 воркера

```
native-max-list-v32          rps=4890.1 requests=146749 dropped=0 failed=0.000% p50=5.7ms p95=10.5ms p99=12.0ms max=30.5ms
native-max-list-v8           rps=4994.9 requests=149851 dropped=0 failed=0.000% p50=1.3ms p95=2.7ms p99=3.3ms max=20.3ms
native-max-send-v32          rps=864.7 requests=25969 dropped=0 failed=0.000% p50=37.1ms p95=40.5ms p99=43.4ms max=49.6ms
native-max-send-v8           rps=846.2 requests=25392 dropped=0 failed=0.000% p50=9.2ms p95=10.7ms p99=11.4ms max=17.0ms
native-rate-s1600-l800       rps=1534.4 requests=47265 dropped=24737 failed=0.000% p50=767.0ms p95=794.8ms p99=803.9ms max=811.0ms
native-rate-s200-l100        rps=300.0 requests=9002 dropped=0 failed=0.000% p50=2.0ms p95=2.4ms p99=2.6ms max=8.2ms
native-rate-s2400-l1200      rps=1540.6 requests=47400 dropped=60602 failed=0.000% p50=771.1ms p95=786.0ms p99=790.0ms max=797.1ms
native-rate-s400-l200        rps=600.0 requests=18001 dropped=0 failed=0.000% p50=2.0ms p95=2.3ms p99=2.6ms max=9.6ms
native-rate-s800-l400        rps=1153.8 requests=35508 dropped=494 failed=0.000% p50=763.7ms p95=788.4ms p99=793.6ms max=797.0ms
symfony-max-list-v32         rps=2732.9 requests=82036 dropped=0 failed=0.000% p50=8.2ms p95=35.2ms p99=37.4ms max=43.8ms
symfony-max-list-v8          rps=2757.7 requests=82768 dropped=0 failed=0.000% p50=1.9ms p95=3.3ms p99=30.2ms max=34.9ms
symfony-max-send-v32         rps=813.5 requests=24437 dropped=0 failed=0.000% p50=39.3ms p95=42.5ms p99=44.1ms max=49.8ms
symfony-max-send-v8          rps=844.2 requests=25333 dropped=0 failed=0.000% p50=9.8ms p95=10.7ms p99=11.3ms max=16.7ms
symfony-rate-s1600-l800      rps=1534.5 requests=47217 dropped=24786 failed=0.000% p50=769.5ms p95=784.1ms p99=796.9ms max=803.7ms
symfony-rate-s200-l100       rps=300.0 requests=9002 dropped=0 failed=0.000% p50=2.3ms p95=2.7ms p99=3.0ms max=6.5ms
symfony-rate-s2400-l1200     rps=1577.8 requests=48541 dropped=59462 failed=0.000% p50=751.4ms p95=784.1ms p99=797.4ms max=806.9ms
symfony-rate-s400-l200       rps=600.0 requests=18002 dropped=0 failed=0.000% p50=2.3ms p95=2.7ms p99=3.2ms max=15.1ms
symfony-rate-s800-l400       rps=1147.3 requests=35315 dropped=687 failed=0.000% p50=775.9ms p95=793.7ms p99=797.7ms max=804.5ms
```
