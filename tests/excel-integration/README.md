# Excel連携のテスト（接続なし）

```sh
php tests/excel-integration/run.php
```

テーマの `wordpress-theme/tsunagu/inc/integrations/` をそのまま読み込み、Microsoft Graph との通信だけを `mock-graph.php`（Excel のテーブルをメモリ上でまねたもの）に差し替えて動かします。
WordPress もネットワークも不要です（PHP 8 と mbstring があれば動きます）。

- `wp-stubs.php`：WordPress の関数を最小限まねたもの（オプション・投稿・メタ・Cron・メール）
- `mock-graph.php`：トークン取得、見出しの読み取り、範囲の読み書き、行の追加をまねる。数式の列（集計列）や、ロック・一時障害・401 などの失敗も差し込める
- `run.php`：確認項目
  - 対応づけ（列名で書く・見出しの表記ゆれ）、値の整え方（数値・複数選択・エリア・添付・先頭記号）
  - 自社購入の複数行と枝番、採番、空行の利用、数式の列
  - 再送（間隔・二重登録の防止・使い切ったら通知）、即失敗（列の不一致・403）、トークンのキャッシュと 401
  - 見回り（Cron の取りこぼし）、保存期間

本番のテーマはこのフォルダを読み込みません（テーマZIPにも入りません）。
実機でしか確かめられない項目は `docs/integration/excel-setup.md` の「4. 実機テスト」にあります。
