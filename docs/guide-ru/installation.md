Установка
============

## Требования

Для того, чтобы все компоненты работали должным образом, требуется хотя бы версия Redis 3.0.

PHP ≥ 8.3 · Yii `~2.0.56` · Predis `^3.8` · [Sentinel / Cluster / TLS](../guide/installation.md#configuration)

## Getting Composer package

Предпочтительным способом установки этого расширения является [composer](https://getcomposer.org/download/).

Либо запустите

```
php composer.phar require --prefer-dist yiisoft/yii2-redis
```

или добавьте

```json
"yiisoft/yii2-redis": "^3.0"
```

в секцию `require` вашего composer.json.

## Конфигурирование приложения

Чтобы использовать это расширение, вам необходимо настроить класс [[yii\redis\Connection|Connection]] в конфигурации вашего приложения:

```php
return [
    //....
    'components' => [
        'redis' => [
            'class' => 'yii\redis\Connection',
            'parameters' => [
                'host' => 'localhost',
                'port' => 6379,
                'database' => 0,
            ],
        ],
    ]
];
```

Это обеспечивает базовый доступ к redis-хранилищу через компонент приложения `redis`:
 
```php
Yii::$app->redis->set('mykey', 'some value');
echo Yii::$app->redis->get('mykey');
```

Смотри [[yii\redis\Connection]] для получения полного списка доступных методов.
