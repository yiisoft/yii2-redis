インストール
============

## 必要条件

全てのコンポーネントが正しく動作するためには、最低限、redis バージョン 3.0 が必要です。

PHP ≥ 8.3 · Yii `~2.0.56` · Predis `^3.8` · [Sentinel / Cluster / TLS](../guide/installation.md#configuration)

## Composer パッケージを取得する

このエクステンションをインストールするのに推奨される方法は [composer](https://getcomposer.org/download/) によるものです。

下記のコマンドを実行してください。

```
php composer.phar require --prefer-dist yiisoft/yii2-redis
```

または、あなたの `composer.json` ファイルの `require` セクションに、

```
"yiisoft/yii2-redis": "^3.0"
```

を追加してください。

## アプリケーションを構成する

このエクステンションを使用するためには、アプリケーション構成情報で [[yii\redis\Connection|Connection]] クラスを構成する必要があります。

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

これで、`redis` アプリケーション・コンポーネントによって、redis ストレージに対する基本的なアクセスが提供されるようになります。
 
```php
Yii::$app->redis->set('mykey', 'some value');
echo Yii::$app->redis->get('mykey');
```

利用可能なメソッドの一覧は [[yii\redis\Connection]] を参照して下さい。
