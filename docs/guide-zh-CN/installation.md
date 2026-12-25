安装
============

## 需求

redis 3.0 版本是所有部件正常工作所必需的。

PHP ≥ 8.3 · Yii `~2.0.56` · Predis `^3.8` · [Sentinel / Cluster / TLS](../guide/installation.md#configuration)

## 获取 Composer 安装包

安装此扩展的首选方式是通过 [composer](https://getcomposer.org/download/)。

可以运行

```
php composer.phar require --prefer-dist yiisoft/yii2-redis
```

或者添加

```json
"yiisoft/yii2-redis": "^3.0"
```

在 `composer.json` 文件中的必要部分。

## 配置应用程序

使用此扩展时，需要在你的应用程序配置中配置 [[yii\redis\Connection|Connection]] 类：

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
