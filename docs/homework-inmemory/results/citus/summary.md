# Замер диалогов через HTTP: citus

- Хранилище: citus; воркеров в кластере: 4; сообщений до замера: 2102948
- Прогрев 10s, замер 30s, k6 1.3.0 на хосте (--network host), стек bench
- Лимиты php: 2 CPU и 512 МБ на приложение, php-fpm static, 4 воркера

```
native-max-list-v32          rps=4593.2 requests=137827 dropped=0 failed=0.000% p50=6.4ms p95=12.0ms p99=14.5ms max=45.6ms
native-max-list-v8           rps=4645.9 requests=139403 dropped=0 failed=0.000% p50=1.5ms p95=1.9ms p99=7.3ms max=49.5ms
native-max-send-v32          rps=2078.6 requests=62387 dropped=0 failed=0.000% p50=15.5ms p95=17.1ms p99=17.8ms max=61.8ms
native-max-send-v8           rps=1965.1 requests=58960 dropped=0 failed=0.000% p50=3.8ms p95=4.7ms p99=5.4ms max=61.1ms
native-rate-s1600-l800       rps=2399.9 requests=72002 dropped=0 failed=0.000% p50=1.8ms p95=4.6ms p99=25.1ms max=36.8ms
native-rate-s200-l100        rps=300.0 requests=9001 dropped=0 failed=0.000% p50=1.6ms p95=1.9ms p99=2.3ms max=3.6ms
native-rate-s2400-l1200      rps=2902.5 requests=88006 dropped=19997 failed=0.000% p50=329.1ms p95=376.0ms p99=733.7ms max=796.7ms
native-rate-s400-l200        rps=600.0 requests=18002 dropped=0 failed=0.000% p50=1.5ms p95=1.8ms p99=2.3ms max=46.1ms
native-rate-s800-l400        rps=1199.9 requests=36001 dropped=0 failed=0.000% p50=1.6ms p95=1.8ms p99=2.3ms max=9.8ms
symfony-max-list-v32         rps=2553.3 requests=76623 dropped=0 failed=0.000% p50=9.0ms p95=36.8ms p99=38.0ms max=41.0ms
symfony-max-list-v8          rps=2554.1 requests=76696 dropped=0 failed=0.000% p50=2.2ms p95=2.7ms p99=30.1ms max=34.2ms
symfony-max-send-v32         rps=1762.6 requests=52908 dropped=0 failed=0.000% p50=17.7ms p95=18.7ms p99=22.6ms max=83.1ms
symfony-max-send-v8          rps=1733.3 requests=52005 dropped=0 failed=0.000% p50=4.3ms p95=5.0ms p99=5.6ms max=76.6ms
symfony-rate-s1600-l800      rps=2259.1 requests=68672 dropped=3330 failed=0.000% p50=403.4ms p95=431.8ms p99=450.7ms max=467.8ms
symfony-rate-s200-l100       rps=300.0 requests=9002 dropped=0 failed=0.000% p50=2.0ms p95=2.4ms p99=2.9ms max=6.7ms
symfony-rate-s2400-l1200     rps=2425.0 requests=73854 dropped=34148 failed=0.000% p50=461.4ms p95=483.5ms p99=837.1ms max=931.7ms
symfony-rate-s400-l200       rps=600.0 requests=18002 dropped=0 failed=0.000% p50=1.9ms p95=2.3ms p99=3.1ms max=8.3ms
symfony-rate-s800-l400       rps=1200.0 requests=36002 dropped=0 failed=0.000% p50=1.9ms p95=2.4ms p99=5.6ms max=57.4ms
```
