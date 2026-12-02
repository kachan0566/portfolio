# 生機生産開始機能 内部設計書（詳細設計）

出典：`External Design Document.md`（画面設計・機能設計・データ設計）  
この文書は **詳細設計** を扱う。コードの書き方の直前までを決める。実装は含まない。

作成日：2026年12月2日

| バージョン | 日付 | 変更内容 |
|---|---|---|
| 1.0.0 | 2026-12-02 | 生産開始登録の③④、生機入荷・数量進捗・発注の維持の詳細、物理ER、クラス図、シーケンス図、⑤整合 |
| 1.0.1 | 2026-12-02 | 図を各節の本文直前へ移す |
| 1.0.2 | 2026-12-02 | 本体の戻り `kind`、POSTの項目名、GET（`create`） |
| 1.0.3 | 2026-12-02 | 入荷GETと失敗文、決まり役の戻り、一覧検索、開始後の付随リスト、一覧の入荷予定日とメモ |

---

| 対象 | ①② | ③④ | 厚さ |
|---|---|---|---|
| 生産開始登録 | 済（本会話前） | 本文書 | 厚い |
| 生機入荷 | 本文書 | 本文書 | 薄い（既存入荷に上限を挟む） |
| 数量・進捗 | 本文書 | 本文書 | 薄い（表に書かない） |
| 発注の維持 | 本文書 | 本文書 | 薄い（今の発注編集に分岐） |

---

# 呼び方

| 日本語 | 表／クラス | ひとまとまり |
|---|---|---|
| 登録1回の表 | `greige_production_starts` / `GreigeProductionStart` | 登録ボタン1回。消費の親。同じ印は1行 |
| 実績の表 | `greige_production_start_lines` / `GreigeProductionStartLine` | ある明細の、ある開始1回。今回分と時点。開始数量の正 |
| 印 | `request_id` | 同じ登録を1回にする。CSRFの `_token` とは別 |

---

# 生産開始登録

## ①シーケンス（外部設計どおり）

画面を開くときの流れは次の図である。印はここで発行する。DBにはまだ書かない。

```mermaid
sequenceDiagram
  actor 利用者
  participant 窓口 as GreigeProductionStartController
  利用者->>窓口: GET 生産開始登録（発注配下）
  窓口->>窓口: UUID を発行
  窓口-->>利用者: 画面（request_id を hidden）
```

登録ボタンを押したあとの流れは次の図である。止める順は発注 → 糸マスタ（id順）→ 引当（糸id順）である。在庫不足は止めたあと、書く前に画面Bである。対象外・許可外はA／B／Dにしない。

```mermaid
sequenceDiagram
  actor 利用者
  participant 窓口 as Controller
  participant 許可 as FormRequest
  participant 本体 as Registrar
  participant DB as 発注と糸マスタと引当
  participant 実績 as 登録1回と実績
  participant 在庫 as YarnInventory
  participant 記入 as Recorder
  participant 引当 as YarnAllocation

  利用者->>窓口: POST（印・明細・今回開始）
  窓口->>許可: 許可外があれば全体拒否
  許可-->>窓口: 通った入力
  窓口->>本体: register
  本体->>DB: まとまり開始
  本体->>DB: 発注を止める
  本体->>DB: 糸マスタを止める
  本体->>DB: 引当を止める
  alt 同じ印が成功済み
    本体-->>窓口: ok（新規に書かない）
    窓口-->>利用者: 発注詳細
  else 入力不備
    本体-->>窓口: A
    窓口-->>利用者: 同じ画面A
  else 必要量が出せない
    本体-->>窓口: D
    窓口-->>利用者: 同じ画面D
  else 実在庫不足
    本体->>在庫: effectiveStockKg
    本体-->>窓口: B
    窓口-->>利用者: 同じ画面B
  else 通る
    本体->>実績: 登録1回1行（印 unique）
    本体->>実績: 実績（今回分）
    本体->>記入: 正のkgを渡す（記入係が負で書く）
    本体->>引当: decreaseForProductionStart
    本体-->>窓口: ok
    窓口-->>利用者: 発注詳細
  end
```

外部設計の段階の順は次である。

```text
入り口（共通の入り口）
    → 開始登録（対象か・入力として認められるか）
        → 糸の確認（実在庫で足りるか）
            → 開始時の反映（まとめて書き込む）
                → 登録成立
```

2・3・4は一つのDBのまとまりである。途中失敗は何も残さない。

画面GET／POSTは発注配下。成功 → 発注詳細。失敗A／B／Dは同じ画面。対象外・許可外はA／B／Dにしない。

## ②役割

窓口と本体の関係は次の図である。2・3・4は本体の `register` の中である。`canFulfill` と `replaceForGreigePo` は開始から呼ばない。

```mermaid
classDiagram
  class GreigeProductionStartController {
    +create(発注ID) View
    +store(FormRequest, 発注ID) Redirect
  }
  class StoreGreigeProductionStartRequest {
    +許可: _token, request_id, lines の selected と purchase_order_line_id と qty_tan
  }
  class GreigeProductionStartRegistrar {
    +register(発注ID, request_id, 行配列) array(kind)
  }
  class GreigeProductionStart {
    +id
    +request_id
    +purchase_order_id
  }
  class GreigeProductionStartLine {
    +id
    +greige_production_start_id
    +purchase_order_line_id
    +qty_tan
  }
  class YarnAllocation {
    +decreaseForProductionStart(発注ID, 糸ごとのkg) void
  }
  class YarnStockMovementRecorder {
    +recordProductionStartConsumption(登録1回, 糸ID, 正のkg, 日) void
  }
  class YarnInventory {
    +effectiveStockKg(糸ID) float
  }

  GreigeProductionStartController --> StoreGreigeProductionStartRequest : 許可
  GreigeProductionStartController --> GreigeProductionStartRegistrar : register
  GreigeProductionStartRegistrar --> GreigeProductionStart : 1行残す
  GreigeProductionStartRegistrar --> GreigeProductionStartLine : 実績
  GreigeProductionStartRegistrar --> YarnInventory : 実在庫
  GreigeProductionStartRegistrar --> YarnStockMovementRecorder : 消費
  GreigeProductionStartRegistrar --> YarnAllocation : 引当減らし
  GreigeProductionStart "1" --> "*" GreigeProductionStartLine
  YarnAllocation ..> GreigeProductionStartRegistrar : 本体が止めたあとだけ
```

| 役割 | クラス | やること |
|---|---|---|
| 窓口 | `GreigeProductionStartController` | GETで印を発行し hidden。POSTは許可済みのうち `selected` がある行だけを本体へ。本体は置かない |
| 入力の許可 | `StoreGreigeProductionStartRequest` | 許可リスト以外が1つでもあれば全体拒否。`validated()` だけは不可 |
| 本体 | `GreigeProductionStartRegistrar` | 公開は `register` 1つ。戻りはいつも配列（`kind`）。2・3・4はその中 |
| 登録1回の行 | `GreigeProductionStart` | 表 `greige_production_starts` |
| 実績の行 | `GreigeProductionStartLine` | 表 `greige_production_start_lines` |

`PurchaseOrderController` に本体を置かない。入荷の本体も呼ばない。

許可する項目：`_token`、`request_id`、`lines`（`selected` / `purchase_order_line_id` / `qty_tan`）。発注はURL。確認用数量は input にしない。

窓口は、`selected` がある行だけを本体へ渡す。本体の引数は、明細ID ＋ 今回開始だけである。

## ③ DB物理

表のつながりは次の図である。実線はDBの外部キー。糸消費の登録1回向きは、種類名＋idでありDBの外部キー列は足さない（図では消費の親として示す）。

```mermaid
erDiagram
  purchase_orders ||--o{ purchase_order_lines : "持つ"
  purchase_orders ||--o{ greige_production_starts : "登録1回"
  purchase_orders ||--o{ yarn_allocations : "糸引当"
  greige_production_starts ||--o{ greige_production_start_lines : "実績"
  purchase_order_lines ||--o{ greige_production_start_lines : "開始数量の正"
  purchase_order_lines ||--o{ receiving_lines : "入荷実績"
  receivings ||--o{ receiving_lines : "入荷1回"
  materials ||--o{ yarn_allocations : "対象"
  materials ||--o{ yarn_stock_movements : "増減"
  greige_production_starts ||--o{ yarn_stock_movements : "消費の親"

  greige_production_starts {
    bigint id PK
    string request_id UK
    bigint purchase_order_id FK
    timestamp created_at
    timestamp updated_at
  }

  greige_production_start_lines {
    bigint id PK
    bigint greige_production_start_id FK
    bigint purchase_order_line_id FK
    decimal qty_tan
    timestamp created_at
    timestamp updated_at
  }

  purchase_orders {
    bigint id PK
  }

  purchase_order_lines {
    bigint id PK
    bigint purchase_order_id FK
    decimal qty_tan
  }

  yarn_allocations {
    bigint id PK
    bigint purchase_order_id FK
    bigint material_id FK
    decimal qty_kg
  }

  yarn_stock_movements {
    bigint id PK
    bigint material_id FK
    string movement_type
    decimal qty_kg
    string reference_type
    bigint reference_id
  }

  receivings {
    bigint id PK
  }

  receiving_lines {
    bigint id PK
    bigint receiving_id FK
    bigint purchase_order_line_id FK
  }

  materials {
    bigint id PK
  }
```

新表は2つ。人間向け番号（`code`）は持たない。累計開始列・現在庫列・明細×糸引当は持たない。

- `request_id` は `string(36)` + unique。`qty_tan` は `decimal(8,2)`
- 外部キーの削除は拒否（restrict）
- 実績の unique は `(greige_production_start_id, purchase_order_line_id)`
- レシピはたどるだけなので、この図には載せない

### 登録1回の表 `greige_production_starts`

| 列名 | 型 | NULL | 制約 | 説明 |
|---|---|---|---|---|
| `id` | bigint PK | NO | 自動採番 | |
| `request_id` | `string(36)` | NO | unique | UUID（ハイフン付き36文字） |
| `purchase_order_id` | FK → `purchase_orders` | NO | 索引兼外部キー。削除は拒否 | どの発注の画面から押したか |
| `created_at` | timestamp | YES | | |
| `updated_at` | timestamp | YES | | |

明細への外部キーは持たない。登録1回は同じ発注の明細を複数まとめられる。明細は実績の表が指す。

### 実績の表 `greige_production_start_lines`

| 列名 | 型 | NULL | 制約 | 説明 |
|---|---|---|---|---|
| `id` | bigint PK | NO | 自動採番 | |
| `greige_production_start_id` | FK → `greige_production_starts` | NO | 削除は拒否。uniqueの左側 | どの登録1回か |
| `purchase_order_line_id` | FK → `purchase_order_lines` | NO | 索引兼外部キー。削除は拒否 | どの発注明細か |
| `qty_tan` | `decimal(8,2)` | NO | | 今回開始（反） |
| `created_at` | timestamp | YES | 開始の時点の正 | 作ったら直さない |
| `updated_at` | timestamp | YES | | |

**ユニーク：** `(greige_production_start_id, purchase_order_line_id)`  
`greige_production_start_id` だけの索引は足さない（uniqueの左側で足りる）。日付の索引は足さない（一覧画面を作らない）。

同じ列に、外部キー用と検索用で索引を2本は作らない。

### 糸の増減が登録1回を指す

| 項目 | 値 |
|---|---|
| `yarn_stock_movements.reference_type` | `greige_production_start` |
| `reference_id` | `greige_production_starts.id` |
| DBの外部キー列 | 足さない（今の `receiving_line` と同じ持ち方） |
| 既存索引 | `(reference_type, reference_id)` で足りる |

定数は既存の `YarnMovementReference` に足す。

### 印

画面GETで発行し hidden。DBには成功確定時だけ書く。同じ印は1行。2連打は同じ印。開き直しの追加開始は新しい印。A／B／Dで同じ画面に戻すときは開き直しではない（同じ印を残す）。数量一致では判定しない。

CSRFの `_token` とは別である。

## ④処理詳細

### 窓口 GET `create`

印はここで発行する。DBには書かない。GETでは発注も糸も止めない。

- 開くたびに新しい UUID を `request_id`（hidden）へ入れる
- A／B／Dで同じ画面に戻すときは、送られてきた印を残す（入力を残すので印も残る）
- 開き直し（もう一度GET）だけ、新しい印にする

出す数字は外部設計の列のままである。足し算は窓口に書かない。決まり役 `GreigeProductionProgress` の明細の数量を使う。開始可能は未生産と同じ（発注 − 累計開始）。進捗の名前は使わない。

開始可能が 0 の行は選べない。今回開始は「—」。今回開始の初期値は空にする。糸の在庫は、開いたときは出さない。

生機の正式でない、または開始できる明細が1件もないときは、開始画面にしない。発注詳細へ戻す。A／B／Dにしない。

### 窓口 POST の項目名

| 画面の項目 | 名前 |
|---|---|
| CSRF | `_token` |
| 印 | `request_id` |
| 対象 | `lines[番号][selected]`（値は `1`） |
| 明細 | `lines[番号][purchase_order_line_id]` |
| 今回開始 | `lines[番号][qty_tan]` |

これ以外が1つでもあれば全体拒否（A／B／Dにしない）。

`selected` が無い行は、`qty_tan` に数字が残っていても登録に含めない。窓口が外してから本体へ渡す。

### 本体 `GreigeProductionStartRegistrar::register`

- 引数：発注ID（URL）、印 `request_id`（UUID文字列）、選んだ行の配列（明細ID ＋ 今回開始反数）
- 日付は画面から受けない。消費の日付はサーバの登録日
- 戻り：いつも配列。例外でA／B／Dを分けない。DBのまとまりの中の例外は、本体が捕まえて D にする

| `kind` | 中身 | 窓口 |
|---|---|---|
| `ok` | `message`（案内文。人間向け番号は無い） | 発注詳細へ |
| `A` | 上の一文と、直す欄の理由 | 同じ画面A。入力を残す |
| `B` | 上の一文と、糸の表と品番ごとの内訳 | 同じ画面B。入力を残す |
| `D` | 上の一文 | 同じ画面D。赤枠も糸の表も出さない |

同じ印で成功済みなら、新しい行は作らず `kind` は `ok`（発注詳細へ）。

対象外・許可外はこの配列にしない。許可外は FormRequest が全体拒否。対象外は窓口が `register` の前で止める。

### 必要量（機能3）

既存の `DemoData::greigeYarnRequirements`（小数第2位・発注全体のm向け）はそのまま使わない。

1. 今回開始の反数を使う
2. `見積m = 今回開始反数 × その発注明細の meters_per_tan`（いまの生機マスタではない）
3. レシピ各行で、まだ丸めずに `qty_per_m × 見積m × (1 + loss_rate)`
4. 選んだ明細を横断し、同じ `material_id` は足す
5. 糸ごとに、足したあと小数第3位に丸める（糸kgのDB・記入係と同じ）

レシピ・控え・糸マスタが欠けたら、糸不足（B）にしない。画面Dである。

実在庫との比較は、合算して丸めた必要kgと `YarnInventory::effectiveStockKg`（増減記録の合計）である。発注残は入れない。`canFulfill` は使わない。

### 引当を減らす

既存の `replaceForGreigePo` は使わない。`YarnAllocation` に `decreaseForProductionStart` を足す。

- 引数：発注ID、糸ごとの必要kg（`material_id` と `qty_kg`。合算・小数第3位済み）
- 戻り：なし（`void`）
- その発注×その糸の行だけを見る
- 行が無い、または残kgが必要量より少ない → 例外。本体がDにする（画面Bにしない）
- 残kgから必要量を引く。0ならその行を消す
- **本体が発注・糸マスタ・引当を止めたあとだけ呼ぶ。このメソッドの中では行を止めない**

### 記入係

`YarnStockMovementRecorder::recordProductionStartConsumption`

- 引数：登録1回の行、糸ID、**正の** kg、登録日
- 記入係が負の数量で `consumption` を書く
- 同じ登録1回×同じ糸（`material_id` も見る）なら書かない
- 戻り：なし（`void`）

### ロック

GETでは止めない。`register` のDBのまとまりの中だけ止める。

止める順（いつもこの順。糸が複数なら id の小さい順）：

1. 対象の発注（`purchase_orders`）1行
2. 使う糸マスタ（`materials`）
3. この発注の引当（`yarn_allocations`）

「在庫を抑える」は現在庫列を止める意味ではない。増減記録の合計を見る前に、糸マスタを止める、という意味である。

止めたあとで、開始できる反数と実在庫を計算する。足りなければここでBにして、まとめを取り消す。足りてから登録1回・実績・消費・引当減らしを書く。同時の在庫不足を4でDにしない。

同じ印の2連打は `request_id` の unique で足りる。登録1回の表を、印のためだけに追加で止めない。

発注明細の行は、同じ発注の開始が必ず発注を止めるので、今回は足さない。

保証する範囲は、生産開始の `register` 同士である。入荷など、別機能が糸マスタを止めない場合の同時実行までは保証しない。

---

# 生機入荷

入荷は生産開始の続きではない。開始した分があるときの、別の作業である。新表は作らない。

## ①シーケンス

生機入荷の流れは次の図である。A／B／Dには分けない。今の入荷画面に理由を返す。

```mermaid
sequenceDiagram
  actor 利用者
  participant 窓口 as ReceivingController
  participant 本体 as ReceivingRegistrar
  participant 発注 as purchase_orders
  participant 開始 as 実績の表

  利用者->>窓口: POST 生機入荷
  窓口->>本体: register（今の引数のまま）
  本体->>発注: 止める
  alt 糸・製品
    本体->>本体: 新しい上限判定に入らない
    本体->>本体: 今の入荷のまま書く
  else 生機・開始実績なし
    本体-->>窓口: 書かない（N反以下とは言わない）
  else 追加入荷可能を超える
    本体->>開始: 累計開始を足す
    本体-->>窓口: N反以下
  else 通る
    本体->>開始: 上限チェック
    本体->>本体: 今どおり入荷を書く（糸は触らない）
    本体-->>窓口: 成功
  end
```

外部設計の順のまま、今の入荷の一本に判定を挟む。

```text
入り口（今の生機入荷画面）
  → 入荷登録（対象か・開始済み分までか）
    → 入荷時の反映（今の入荷の書き込み。糸は動かさない）
```

1. 糸・製品の入荷には入らない（今のまま）
2. 生機だけ、書き込む前に「開始実績があるか」「今回分 ≤ 累計開始 − 累計入荷」を見る
3. 通ったら、今どおり入荷1回と入荷実績を残す
4. 糸の増減と引当は、この流れでは呼ばない

## ②役割

入荷・進捗・維持で足すクラスの関係は次の図である。新しい入荷本体は作らない。進捗だけ決まり役を足す。進捗・維持の②でもこの図を使う。

```mermaid
classDiagram
  class ReceivingController {
    +create()
    +store()
  }
  class ReceivingRegistrar {
    +register(...) array
  }
  class GreigeProductionProgress {
    +forLine() array
    +forOrder() array
  }
  class PurchaseOrderController {
    +edit()
    +update()
    +patchArrival()
  }
  class GreigeProductionStartController {
    +create()
  }
  class PurchaseOrderDisplay
  class PurchaseOrderLineDisplay

  ReceivingController --> ReceivingRegistrar
  ReceivingController ..> GreigeProductionProgress : GETの入荷可能
  ReceivingRegistrar ..> GreigeProductionStartLine : 開始合計を見る
  PurchaseOrderController --> GreigeProductionProgress : 生機の表示
  PurchaseOrderController ..> GreigeProductionStart : 開始後か
  GreigeProductionStartController ..> GreigeProductionProgress : GETの数量
  GreigeProductionProgress ..> GreigeProductionStartLine : 累計開始
  PurchaseOrderDisplay --> 糸と製品の工程 : 生機の進捗には使わない
```

| 役割 | 誰 | やること |
|---|---|---|
| 窓口 GET | 今の `ReceivingController::create` | 生機のとき決まり役の数量を使う。上限の本判定は持たない |
| 窓口 POST | 今の `ReceivingController` | 今どおり受け取り、本体へ渡す。上限の判定は持たない |
| 本体 | 今の `ReceivingRegistrar` | 公開は今どおり `register` 1つ。生機のときだけ、書き込む前に判定する |

新しい入荷用サービスは作らない。`GreigeProductionStartRegistrar` は入荷から呼ばない。

判定を窓口や FormRequest だけに置かない。上限は登録時点なので、書くのと同じまとまりの中で見る。

## ③ DB物理

入荷用の新表・新列は無い。表のつながりは生産開始登録の③のERを見る。

| 見るもの | 出どころ |
|---|---|
| 開始実績があるか | 実績の表に、その発注明細の行があるか |
| 累計開始 | 実績の表の `qty_tan` を、その発注明細で足す |
| 累計入荷 | 今どおり（入荷実績が正。発注明細の控えあり） |
| 追加入荷可能 | 累計開始 − 累計入荷（残さない） |

実績の `purchase_order_line_id` は、生産開始の③で外部キー兼索引済みである。

## ④処理詳細

### 窓口 GET `create`

糸・製品は今のまま（残数）。生機だけ、出す数と出す対象を変える。GETでは発注を止めない。

- 待ち一覧も明細の「入荷可能」も、決まり役 `forLine` の `in_progress_qty_tan`（生産中＝累計開始 − 入荷済）を使う。窓口は足し算しない
- 入荷可能が 0 より大きい生機だけ、待ちに出す。開始が無い生機は入荷可能が 0 なので出ない（別判定は作らない）
- 入荷可能が 0 の行は選べない。今回入荷は「—」

上限の本判定は、POST の `register` の中である。

### 本体 `register`

`register` の引数と成功時の戻り（`code` / `message`）は今のままである。開始のA／B／Dには合わせない。窓口が種類を見分けて振り分ける必要は無い。

だめなときは今どおり例外（`InvalidArgumentException`）。窓口は捕まえて、今の入荷画面の赤い枠に出す。同じ画面に止まる。

| いつ | 文言 |
|---|---|
| 開始実績が無い明細がある | 「開始していない明細は入荷できません。」（「N反以下」とは言わない） |
| 追加入荷可能を超える | 「N反以下で入力してください。」N はその明細の追加入荷可能 |

1件でもだめなら、その入荷全体を書かない。超えた行が複数なら、行ごとに「（品番）N反以下で入力してください。」を並べる。

糸・製品はこの判定に入らない。今の例外のままである。

生機のときの中の順：

1. DBのまとまりを始める（今どおり）
2. 発注の行を止める（追加入荷可能を登録時点で見る。生産開始と同じ）
3. 今どおり、種別と「明細がこの発注か」を見る
4. 各明細に開始実績があるか。無い → 書かない。数量の「N反以下」としては扱わない
5. 今回入荷 ≤ 累計開始 − 累計入荷。超える → 書かない。「N反以下」
6. 通ったら、今どおり入荷1回・入荷実績・反を書く。糸の記入係も引当減らしも呼ばない

糸マスタは止めない。生産開始との同時ずれは、両方とも発注を止めるので足りる。

糸・製品は 4・5 に入らない。今の入荷のまま動く。

---

# 数量・進捗

「受けて、止めて、書く」ではない。同じ決まりを当てはめて画面に出す。未生産などを別表に保存し直さない。

## ①シーケンス

詳細・一覧を開くときの流れは次の図である。開始・入荷の本体は呼ばない。決まり役は読み取りだけである。行は明細の数量、まとめは発注全体の数量である。

```mermaid
sequenceDiagram
  actor 利用者
  participant 画面 as PurchaseOrderController
  participant 決まり as GreigeProductionProgress
  participant 実績 as 実績の表

  利用者->>画面: 生機の詳細または一覧
  画面->>決まり: 行ごと／発注まとめ
  決まり->>実績: 累計開始を足す
  決まり-->>画面: 未生産・生産中・入荷済みと進捗名
  画面-->>利用者: 表示（保存しない）
```

入口は次である。決まりは1つ。

```text
開始が成功する
入荷が成功する      → 同じ決まり → 詳細・一覧に出る
生機の詳細・一覧を開く
開始登録の画面を開く  → 同じ決まりの数量だけ（進捗名は出さない）
入荷登録の画面を開く  → 同じ決まりの生産中を入荷可能として使う
```

開始の本体も入荷の本体も、進捗用の表を書かない。画面を開いたときに計算する。成功画面用に別の数字は持たない。糸・製品には当てない。

## ②役割

クラスの関係は生機入荷の②の図である。

| 役割 | 誰 | やること |
|---|---|---|
| 決まり役 | `GreigeProductionProgress`（新規） | `forLine`（明細1行）、`forOrder`（発注1件）。数量と進捗名を返す |
| 画面 | 今の発注詳細・発注一覧 | 決まり役の結果を出すだけ。計算しない。保存しない。一覧検索も `forLine` の進捗名 |
| 開始画面 GET | `GreigeProductionStartController::create` | 決まり役の明細の数量だけ使う。進捗名は出さない |
| 入荷画面 GET | `ReceivingController::create` | `in_progress_qty_tan` を入荷可能として使う |
| 開始の本体・入荷の本体 | 今のまま | 進捗を書かない |

既存の `PurchaseOrderDisplay` / `PurchaseOrderLineDisplay` は糸・製品の工程用として残す。生機は工程マスに生産進捗と入荷進捗を並べるので、そちらには載せない。開始の `register` からは呼ばない。

## ③ DB物理

進捗用の表も列も作らない。生機の表示の正に、`purchase_order_lines.stage` の手置きは使わない。表のつながりは生産開始登録の③のERを見る。

| 使うもの | 出どころ |
|---|---|
| 発注数量 | 今の発注明細（反） |
| 累計開始 | 実績の表の `qty_tan` を、その明細で足す |
| 累計入荷 | 今どおり（入荷実績が正） |
| 開始実績の有無 | 実績の表に行があるか |

## ④処理詳細

読み取りだけである。DBのまとまりもロックもしない。

`forLine`（明細1行）と `forOrder`（発注1件）の戻りは、同じ形の配列である。

| キー | 意味 |
|---|---|
| `qty_tan` | 発注（反） |
| `started_qty_tan` | 累計開始 |
| `unstarted_qty_tan` | 未生産（開始可能と同じ） |
| `in_progress_qty_tan` | 生産中（入荷可能と同じ） |
| `received_qty_tan` | 入荷済み |
| `production_progress` | 生産進捗の名前。出さないときは空文字 |
| `receiving_progress` | 入荷進捗の名前 |

`forOrder` も同じキー。見る単位が発注全体なだけである。進捗名の条件は外部設計の表。④で作り直さない。

- 開始画面 GET：明細の数量だけ使う（発注・累計開始・開始可能＝未生産・入荷済）。進捗名は出さない
- 入荷画面 GET：`in_progress_qty_tan` を入荷可能として使う

**単位の当て方（⑤で確定）：** 行は明細の数量に同じ条件を当てる。まとめは発注全体の数量に同じ言葉を当てる（「発注の一部だけ開始」など）。別ルールは作らない。見る単位が違うだけである。

Blade や Controller が `qty_tan` を直接足さない。

### 一覧の検索

検索欄は今どおり1つ。列は増やさない。当たりは決まり役 `forLine`。窓口は足さない。

| 対象 | 残す条件 |
|---|---|
| 生機の行 | 選んだ言葉が `production_progress` または `receiving_progress` と一致 |
| 糸・製品の行 | 今どおり工程名 |

候補：生機は発注済、一部生産中、生産中、未入荷、一部入荷、入荷済み。生機から外すのは織編機投入済。糸・製品は今の工程名。下書き・キャンセルは今どおり残す。

「発注済」は、生機の生産進捗でも、糸・製品の工程でも残してよい。全量入荷の生機は `production_progress` が空なので、「入荷済み」では見つかり、「生産中」では見つからない。

---

# 発注の維持

1本の登録流れではない。入口は5つ。新しい本体は作らない。

## ①シーケンス

開始後の発注を保存する流れは次の図である。

```mermaid
sequenceDiagram
  actor 利用者
  participant 窓口 as PurchaseOrderController
  participant 発注 as purchase_orders
  participant 開始 as 実績の表

  利用者->>窓口: 生機の編集を保存
  窓口->>発注: 止める
  窓口->>開始: この発注の開始があるか
  alt 開始前
    窓口->>窓口: 今の編集のまま（引当の作り直しを含む）
  else 開始後・禁止あり
    窓口-->>利用者: 何も変えない
  else 開始後・付随だけ
    窓口->>発注: 仕入先・納入先・発注日・納期・入荷予定・メモ
    Note over 窓口: 引当は作り直さない
    窓口-->>利用者: 成功
  end
```

入口は次の5つである。

```text
開始後の生機を保存する
  → 付随情報だけなら更新（引当は作り直さない）
  → 数量・品番・取消・開始済みの修正なら、何も変えない

生機の編集画面を開く
  → 工程を手で変える操作を出さない（開始の前でも後でも）

下書きの生機を正式にする
  → 正式にするだけ。開始はしない。引当は下書きのまま

一覧から入荷予定日とメモを直す
  → 付随なので通す（開始後も）。引当は触らない
```

開始の本体は維持を呼ばない。下書きの正式化の中で開始登録まで行かない。糸・製品の編集の本体は、この5つに入らない（一覧の入荷予定日とメモは、糸・製品も今の `patchArrival` のまま直せる）。

## ②役割

クラスの関係は生機入荷の②の図である。

窓口は今の `PurchaseOrderController`（編集の表示と保存、一覧の `patchArrival`）。`GreigeProductionStartRegistrar` は呼ばない。

| 仕事 | 担い手 |
|---|---|
| 付随情報の編集 | 保存。開始後の生機なら付随だけ更新。糸引当を作り直さない（`setAllocationsForGreigePo` は開始後は呼ばない） |
| 生産・引当の変更禁止 | 同じ保存。禁止が1つでもあれば全体を適用しない |
| 手動工程の廃止 | 編集画面で工程タグを出さない。来ても保存しない |
| 下書きの正式化 | 同じ保存で正式にするだけ。開始登録はしない |
| 一覧の入荷予定日とメモ | 今の `patchArrival`。開始後の生機でも通す。引当は触らない |

開始前の生機と糸・製品は、今の編集のままである。進捗の決まり役は維持の判定には使わない。

## ③ DB物理

維持用の新表・新列は無い。表のつながりは生産開始登録の③のERを見る。「開始後か」は、実績の表にその発注の行があるかで見る。索引は登録1回の表の `purchase_order_id`（外部キー兼）で足りる。

## ④処理詳細

公開メソッドは増やさない。開始のA／B／Dには合わせない。今の編集画面に、できない理由を返す。

**開始後の生機（その発注の実績がある）**

1. 発注の行を止める
2. 禁止が1つでもある（数量・品番・取消・開始済みの修正、工程の手動変更、状態の変更）→ 全体を書かない。引当も触らない
3. 付随だけ → それだけ更新。`setAllocationsForGreigePo` は呼ばない
4. 工程の値は、画面に出さなくても送られてきたら 2 と同じく通さない

**開始後に通す付随**

| 画面 | 名前 |
|---|---|
| 依頼先 | `supplier_id` |
| 出荷先 | `ship_to_id` |
| 発注日 | `order_date` |
| 納期 | `due_date` |
| 入荷予定日 | `finish_date` |
| メモ | `arrival_memo` |
| CSRF / PUT | `_token`、`_method`（確認用。許可外にしない） |

通さない：数量・品番（`name` を付けない。付いてきたら全体を書かない）、取消、開始済みの修正、工程（`stage`、`line_stages`。来ても全体を書かない）。

**状態 `status`：** 開始後はセレクトを出さない。今の値と同じ（hidden でも）→ 通す。状態は変えない。今の値と違う（キャンセルを含む）→ 通さない。全体を書かない。

禁止が1つでもあれば、付随も書かない。引当も触らない。

**開始前の生機：** 今の編集のまま（引当の作り直しを含む）。

**下書きの正式化（開始前）：** 状態を正式にする。引当は下書き時点の行を残す。`register` は呼ばない。

**手動工程（表示）：** 生機の編集では工程タグを出さない。開始の前でも後でも同じ。詳細・一覧の枠は残し、中身は進捗の決まり役である。

**一覧の入荷予定日とメモ（`patchArrival`）**

仕事は入荷予定日とメモ。新しいメソッドは増やさない。

- 一覧に、入荷予定日とメモの両方を直す欄を出す（メモは hidden にしない）
- 見る名前は `expected_arrival_date` と `arrival_memo`
- 開始後の生機でも通す。引当は触らない。発注は止める
- 糸・製品と開始前の生機も、同じ2つを直せる
- 検索条件の hidden と `_token` / `_method` は確認用。許可外にしない

---

# ⑤整合

新しい約束を増やさない。外部設計・③④・図の食い違いを潰す。

大きな矛盾は無い。確認して確定した点：

1. 進捗名は、まとめは発注全体、行は明細（上記④）
2. 開始後の付随は依頼先・出荷先・発注日・納期・入荷予定日・メモ（上記④）

揃っていることの要約：

- 開始の失敗分け（A/B/D）を入荷・維持にコピーしない
- 本体の戻りはいつも配列（`kind` は `ok` / `A` / `B` / `D`）。対象外・許可外は配列にしない
- POSTの許可は `_token`、`request_id`、`lines`（`selected` / `purchase_order_line_id` / `qty_tan`）
- GETの数量は決まり役。印は開き直しだけ新しい（A／B／Dの再表示は同じ印）
- 入荷GETの入荷可能は決まり役の `in_progress_qty_tan`。失敗は例外の一文（A/B/Dにしない）
- 決まり役の戻りは `forLine` / `forOrder` の同じキー。一覧検索は生機が進捗名、糸・製品が工程
- 開始後の付随は依頼先・出荷先・発注日・納期・入荷予定日・メモ。`status` の変更と工程は通さない
- 一覧の `patchArrival` は入荷予定日とメモ。開始後も通す
- 同時の在庫不足は、止めたあと機能3でB。4でDにしない
- 必要量は明細の `meters_per_tan`、合算してから小数第3位
- 消費の親は登録1回。`reference_type` は `greige_production_start`（DBの外部キーではない）
- 入荷と開始実績の間に外部キーは無い。上限は計算

---

# 実装に入るとき

順の目安：表の作成 → 開始の窓口と本体 → 入荷の上限 → 進捗の決まり役 → 発注編集の止め。

本文書は詳細設計である。実装は別作業である。
