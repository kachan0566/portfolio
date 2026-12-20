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
| 1.0.4 | 2026-12-10 | 糸増減の重複制約を見直し、開始ごと・糸ごとの消費記録と既存の糸入荷の重複防止を両立 |
| 1.0.5 | 2026-12-10 | 入口の可否を決まり役の判定1つにし、発注詳細と開始画面GETがそれを使う |
| 1.0.6 | 2026-12-10 | キャンセル済みを生産開始の対象外とし、開始画面を開けないときの共通エラーを明記 |
| 1.0.7 | 2026-12-15 | 本体 `register` が外部設計「2. 開始登録」の条件②（入力不備A）を見ること、上限超過はBにしないことを明記 |
| 1.0.8 | 2026-12-15 | 窓口 POST `store`。条件①の置き場所と、未生産0・選択0件を対象外にしないことを明記 |
| 1.0.9 | 2026-12-16 | 必要量の比較（同量は足りる）、丸め後 `0.000` は D、B の合計・不足量・品番別（丸め前）を明記 |
| 1.0.10 | 2026-12-16 | 同じ印の成功済みは `register` の先頭。`ok` の案内と `session('success')`。引当不足は `InvalidArgumentException`。開始の消費に備考は書かない |
| 1.0.11 | 2026-12-18 | 生機入荷の未決を閉じる。許可 FormRequest、GET の forOrder、本体の forLine と exists、同一明細2行、反映できない一文 |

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

画面を開くときの流れは次の図である。入口の可否は決まり役を見る。可のときだけ印を発行する。DBにはまだ書かない。

```mermaid
sequenceDiagram
  actor 利用者
  participant 窓口 as GreigeProductionStartController
  participant 決まり as GreigeProductionProgress
  利用者->>窓口: GET 生産開始登録（発注配下）
  窓口->>決まり: canOpenStart
  alt 否
    窓口-->>利用者: 発注詳細へ戻す（共通エラーを表示）
  else 可
    窓口->>窓口: UUID を発行
    窓口-->>利用者: 画面（request_id を hidden）
  end
```

登録ボタンを押したあとの流れは次の図である。同じ印の成功済みは、まとまりを始める前に見る。止める順は発注 → 糸マスタ（id順）→ 引当（糸id順）である。在庫不足は止めたあと、書く前に画面Bである。対象外・許可外はA／B／Dにしない。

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
  alt 同じ印がこの発注で成功済み
    本体-->>窓口: ok（以降しない）
    窓口-->>利用者: 発注詳細
  else 未登録
    本体->>DB: まとまり開始
    本体->>DB: 発注を止める
    本体->>DB: 糸マスタを止める
    本体->>DB: 引当を止める
    alt 入力不備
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
    +create(発注ID) View または Redirect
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
| 窓口 | `GreigeProductionStartController` | GETは決まり役 `canOpenStart` を見る。否なら開始画面にしない。可なら印を発行し hidden。POSTは許可済みのうち `selected` がある行だけを本体へ。本体は置かない。入口の可否も置かない。対象（条件①）は POST で見る。|
| 入力の許可 | `StoreGreigeProductionStartRequest` | 許可リスト以外が1つでもあれば全体拒否。`validated()` だけは不可 |
| 本体 | `GreigeProductionStartRegistrar` | 公開は `register` 1つ。戻りはいつも配列（`kind`）。2・3・4はその中 |
| 登録1回の行 | `GreigeProductionStart` | 表 `greige_production_starts` |
| 実績の行 | `GreigeProductionStartLine` | 表 `greige_production_start_lines` |

`PurchaseOrderController` に本体を置かない。入口の可否も置かない。詳細の「生産開始」は決まり役 `canOpenStart` だけを見る。入荷の本体も呼ばない。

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
  greige_production_starts ||..o{ yarn_stock_movements : "消費の親（種類名＋ID）"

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
    bigint dedupe_material_key "重複判定用。DBが計算"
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
| `movement_type` | `consumption` |
| DBの外部キー列 | 足さない（今の `receiving_line` と同じ持ち方） |
| 参照先の検索用索引 | 既存の `(reference_type, reference_id)` を維持する |

定数は既存の `YarnMovementReference` に足す。

#### 糸増減の重複制約

既存の3列 `(reference_type, reference_id, movement_type)` の重複禁止では、同じ開始登録に対する消費は糸が違っても重複と判定される。開始の消費を糸ごとに残し、既存の糸入荷の重複防止も維持するため、この制約を置き換える。

- `yarn_stock_movements` に `dedupe_material_key`（`material_id` と同じ整数型）を追加する。値はDBが計算し、アプリから書き込まない。
- `reference_type = 'greige_production_start'` かつ `movement_type = 'consumption'` のときは、`dedupe_material_key` を `material_id` にする。それ以外は `0` にする。`0` は判定専用で、実際の `material_id` は変更しない。
- 新しい重複禁止の組み合わせは `(reference_type, reference_id, movement_type, dedupe_material_key)` とする。同じ開始登録では、別の糸の消費は保存でき、同じ糸の消費は2件保存できない。糸入荷では判定用の値が常に `0` なので、同じ入荷明細の増加記録は糸が違っても2件保存できない。
- 既存DBを更新するマイグレーションでは、判定用の列と新しい制約を追加してから、旧制約 `yarn_movements_ref_type_unique` を外す。既存の増減記録・検索用索引・参照列の `NULL` の扱いは維持する。`ReceivingLineTotals.php` の入荷数量の集計は変更しない。

### 印

画面GETで発行し hidden。DBには成功確定時だけ書く。同じ印は1行。2連打は同じ印。開き直しの追加開始は新しい印。A／B／Dで同じ画面に戻すときは開き直しではない（同じ印を残す）。数量一致では判定しない。成功済みの見方は「本体 `register`」。

CSRFの `_token` とは別である。

## ④処理詳細

### 窓口 GET `create`

入口の可否は決まり役 `canOpenStart` を見る。発注の種類・状態や開始できる明細の有無の判定は窓口に書かない。発注詳細の「生産開始」も同じ判定である。

存在する発注で否のときは開始画面にせず、その発注の詳細へ戻す。戻った先の既存のエラー表示枠に「この発注では生産開始画面を開けません。」を一度だけ表示する。A／B／Dにせず、印も発行しない。開始実績・糸在庫・引当は変更しない。

可のときだけ、印をここで発行する。DBには書かない。GETでは発注も糸も止めない。

- 開くたびに新しい UUID を `request_id`（hidden）へ入れる
- A／B／Dで同じ画面に戻すときは、送られてきた印を残す（入力を残すので印も残る）
- 開き直し（もう一度GET）だけ、新しい印にする

出す数字は外部設計の列のままである。足し算は窓口に書かない。決まり役 `GreigeProductionProgress` の明細の数量を使う。開始可能は未生産と同じ（発注 − 累計開始）。進捗の名前は使わない。

開始可能が 0 の行は選べない。今回開始は「—」。今回開始の初期値は空にする。糸の在庫は、開いたときは出さない。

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

### 窓口 POST `store`

許可は「窓口 POST の項目名」である。数量の正しさと開始可能は見ない。

対象は外部設計「2. 開始登録」の条件①である。窓口が `register` の前で見る。本体と FormRequest と決まり役 `canOpenStart` には置かない。

次をすべて満たすときだけ対象である。

1. 発注が生機として存在する
2. 登録時点の状態が下書きでもキャンセル済みでもない（画面を開いたあとにキャンセル済みになった場合を含む）
3. 選んだ明細が、すべてその発注のものである。1件でも他発注・存在しない明細なら、全体を対象外にする（正常な行だけ通さない）

1つでも欠ければ対象外である。`register` を呼ばない。A／B／Dにしない。下書きは正式化しない。見せ方（遷移先・番号・文言）はここでは決めない。

次は条件①に含めない。対象外にしない。

- 未生産が 0 の明細しかないこと（開始可能の超過は本体の A。入口の `canOpenStart` を流用しない）
- 選んだ行が 0 件であること（本体の A。欄の理由は付けない）

`selected` が無い行は含めない（「窓口 POST の項目名」）。対象なら、選んだ行だけを明細ID ＋ 今回開始として本体へ渡す。戻り `kind` の画面は本体の表どおり。

`kind` が `ok` のとき、本体の `message` を既存の `session('success')` に載せ、同じ発注の詳細へ戻す。印が成功済みかは、窓口では見ない。

### 本体 `GreigeProductionStartRegistrar::register`

- 引数：発注ID（URL）、印 `request_id`（UUID文字列）、選んだ行の配列（明細ID ＋ 今回開始反数）
- 日付は画面から受けない。消費の日付はサーバの登録日
- 戻り：いつも配列。例外でA／B／Dを分けない。DBのまとまりの中の例外は、本体が捕まえて D にする

| `kind` | 中身 | 窓口 |
|---|---|---|
| `ok` | `message`（「生産開始を登録しました。」人間向け番号は無い） | `session('success')` に載せ、発注詳細へ |
| `A` | 上の一文と、直す欄の理由 | 同じ画面A。入力を残す |
| `B` | 上の一文と、糸の表と品番ごとの内訳 | 同じ画面B。入力を残す |
| `D` | 上の一文 | 同じ画面D。赤枠も糸の表も出さない |

同じ印の成功済みは、この `register` の先頭で見る（条件②・糸の確認・ロックより前）。この発注 × この印のヘッダがあるときだけ成功済みとする。以降の判定も書き込みもしない。新しい行は作らず `kind` は `ok`。窓口と FormRequest では見ない。

対象外・許可外はこの配列にしない。許可外は FormRequest が全体拒否。対象外は窓口が `register` の前で止める。対象の中身は「窓口 POST `store`」である。

外部設計「2. 開始登録」の条件②（選んだ内容が認められるか）は、この `register` が見る。窓口と FormRequest には置かない。入口の可否 `canOpenStart` は使わない。

見るのは、窓口から渡された選んだ行だけである。未選択行は来ない。次をこの順で見る。1件でも不可なら全体を `kind = A` にし、一部だけを糸の確認へ渡さない。数量は直さない。この段階では保存しない。

1. 選んだ行が1件以上あるか（0件なら A。欄の理由は付けない）
2. 同じ明細IDを2行以上選んでいないか（重複なら A。合算しない。片方だけ通さない）
3. 今回開始が反の正しい数か（0.25以上、0.25刻み。0・負・文字・m は不可。該当欄に理由）
4. **登録時点**の開始可能以下か。開始可能は決まり役 `forLine` の `unstarted_qty_tan`（発注 − 累計開始。入荷済は引かない）。画面の確認用数量は使わない。超過は該当欄に理由。別明細の実績は含めない

0件と重複と数量の不備は、シーケンス図の「入力不備」である。上限は、発注を止めたあと（登録時点）の開始可能で見る。開始可能を超えても B にしない（B は実在庫不足）。

`A` の一文と欄の文言は外部設計「エラー」どおり。糸の内訳は出さない。通った行（明細ID ＋ 今回開始）だけを、糸の確認へ渡す。

### 必要量（機能3）

既存の `DemoData::greigeYarnRequirements`（小数第2位・発注全体のm向け）はそのまま使わない。

1. 今回開始の反数を使う
2. `見積m = 今回開始反数 × その発注明細の meters_per_tan`（いまの生機マスタではない）
3. レシピ各行で、まだ丸めずに `qty_per_m × 見積m × (1 + loss_rate)`
4. 選んだ明細を横断し、同じ `material_id` は足す
5. 糸ごとに、足したあと小数第3位に丸める（糸kgのDB・記入係と同じ）

レシピ・控え・糸マスタが欠けたら、糸不足（B）にしない。画面Dである。

実在庫との比較は、合算して丸めた必要kgと `YarnInventory::effectiveStockKg`（増減記録の合計）である。発注残は入れない。`canFulfill` は使わない。

必要kg が実在庫以下なら足りる（同量は足りる）。1種類でも必要kg が実在庫より大きいなら不足（B）。

糸ごとに丸めた必要kg が `0.000` の糸が1つでもあれば、必要量が出せない（D）。在庫比較（B）へ進まない。欠けたときと同じく、ほかの糸が在庫不足でも B にしない。

B の合計必要量と不足量は、判定に使った糸ごとの必要kg（合算してから小数第3位）を使う。不足量はその必要kg − 実在庫。足りない糸だけ出す。
品番ごとの必要量は丸め前（明細×糸の計算値）を出す。判定には使わない。品番別の足し算が合計列とずれてもよい。

### 引当を減らす

既存の `replaceForGreigePo` は使わない。`YarnAllocation` に `decreaseForProductionStart` を足す。

- 引数：発注ID、糸ごとの必要kg（`material_id` と `qty_kg`。合算・小数第3位済み）
- 戻り：なし（`void`）
- その発注×その糸の行だけを見る
- 行が無い、または残kgが必要量より少ない → `InvalidArgumentException`。本体が捕まえて D にする（画面Bにしない）。開始専用の例外クラスは作らない
- 残kgから必要量を引く。0ならその行を消す
- **本体が発注・糸マスタ・引当を止めたあとだけ呼ぶ。このメソッドの中では行を止めない**

### 記入係

`YarnStockMovementRecorder::recordProductionStartConsumption`

- 引数：登録1回の行、糸ID、**正の** kg、登録日
- 記入係が負の数量で `consumption` を書く
- 備考 `note` は書かない（`NULL`）。既存の糸入荷のデフォルト文言は使わない
- 同じ登録1回×同じ糸（`material_id` も見る）なら書かない
- DB側も「③ DB物理 → 糸増減の重複制約」で、同じ登録1回×同じ糸の消費の二重保存を防ぐ
- 戻り：なし（`void`）

### ロック

GETでは止めない。`register` のDBのまとまりの中だけ止める。

止める順（いつもこの順。糸が複数なら id の小さい順）：

1. 対象の発注（`purchase_orders`）1行
2. 使う糸マスタ（`materials`）
3. この発注の引当（`yarn_allocations`）

「在庫を抑える」は現在庫列を止める意味ではない。増減記録の合計を見る前に、糸マスタを止める、という意味である。

止めたあとで、開始できる反数と実在庫を計算する。足りなければここでBにして、まとめを取り消す。足りてから登録1回・実績・消費・引当減らしを書く。同時の在庫不足を4でDにしない。開始できる反数を超える入力は A（入力不備）。B は、必要量に対して実在庫が足りないときだけである。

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
  participant 許可 as FormRequest
  participant 本体 as ReceivingRegistrar
  participant 発注 as purchase_orders
  participant 決まり as GreigeProductionProgress
  participant 開始 as 実績の表

  利用者->>窓口: POST 生機入荷
  窓口->>許可: 許可外があれば全体拒否
  許可-->>窓口: 通った入力
  窓口->>本体: register（今の引数のまま）
  本体->>発注: 止める
  alt 糸・製品
    本体->>本体: 新しい上限判定に入らない
    本体->>本体: 今の入荷のまま書く
  else 生機・同じ明細が2行
    本体-->>窓口: 書かない（N反以下とは言わない）
  else 生機・開始実績なし
    本体->>開始: 行があるか
    本体-->>窓口: 書かない（N反以下とは言わない）
  else 追加入荷可能を超える
    本体->>決まり: forLine
    本体-->>窓口: N反以下
  else 通る
    本体->>本体: 今どおり入荷を書く（糸は触らない）
    alt 書けない
      本体-->>窓口: 内容は変わっていない
    else できた
      本体-->>窓口: 成功
    end
  end
```

外部設計の順のまま、今の入荷の一本に判定を挟む。

```text
入り口（今の生機入荷画面）
  → 入荷登録（対象か・開始済み分までか）
    → 入荷時の反映（今の入荷の書き込み。糸は動かさない）
```

1. 糸・製品の入荷には入らない（今のまま）
2. 生機だけ、書き込む前に「開始実績があるか」「今回分 ≤ 追加入荷可能（累計開始 − 累計入荷。負なら0反）」を見る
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
  class StoreReceivingRequest {
    +許可: 今の入荷画面が送る項目
  }
  class ReceivingRegistrar {
    +register(...) array
  }
  class GreigeProductionProgress {
    +forLine() array
    +forOrder() array
    +canOpenStart(発注) bool
  }
  class PurchaseOrderController {
    +show()
    +edit()
    +update()
    +patchArrival()
  }
  class GreigeProductionStartController {
    +create()
  }
  class PurchaseOrderDisplay
  class PurchaseOrderLineDisplay

  ReceivingController --> StoreReceivingRequest : 許可
  ReceivingController --> ReceivingRegistrar
  ReceivingController ..> GreigeProductionProgress : GETの入荷可能
  ReceivingRegistrar ..> GreigeProductionProgress : 追加入荷可能
  ReceivingRegistrar ..> GreigeProductionStartLine : 開始実績の有無
  PurchaseOrderController --> GreigeProductionProgress : 生機の表示と入口の可否
  PurchaseOrderController ..> GreigeProductionStart : 開始後か
  GreigeProductionStartController ..> GreigeProductionProgress : GETの数量と入口の可否
  GreigeProductionProgress ..> GreigeProductionStartLine : 累計開始
  PurchaseOrderDisplay --> 糸と製品の工程 : 生機の進捗には使わない
```

| 役割 | 誰 | やること |
|---|---|---|
| 窓口 GET | 今の `ReceivingController::create` | 生機のとき決まり役の数量を使う。上限の本判定は持たない |
| 入力の許可 | `StoreReceivingRequest`（新規） | 許可リスト以外が1つでもあれば全体拒否。数量・上限は見ない。この POST は種別で分けない |
| 窓口 POST | 今の `ReceivingController::store` | 今どおり受け取り、本体へ渡す。上限の判定は持たない。本体の例外を捕まえて今の入荷画面の赤い枠に出す |
| 本体 | 今の `ReceivingRegistrar` | 公開は今どおり `register` 1つ。生機のときだけ、書き込む前に判定する |

新しい入荷用サービスは作らない。`GreigeProductionStartRegistrar` は入荷から呼ばない。

判定を窓口や FormRequest だけに置かない。上限は登録時点なので、書くのと同じまとまりの中で見る。許可は FormRequest。上限は本体。

## ③ DB物理

入荷用の新表・新列は無い。表のつながりは生産開始登録の③のERを見る。

| 見るもの | 出どころ |
|---|---|
| 開始実績があるか | 実績の表に、その発注明細の行があるか（`exists`。累計が 0 かどうかではない） |
| 累計開始 | 実績の表の `qty_tan` を、その発注明細で足す（決まり役 `forLine` が読む） |
| 累計入荷 | 今どおり（入荷実績が正。発注明細の控えは見ない） |
| 追加入荷可能 | 決まり役 `forLine` の `in_progress_qty_tan`（累計開始 − 累計入荷。負なら決まり役が 0 反） |

実績の `purchase_order_line_id` は、生産開始の③で外部キー兼索引済みである。

## ④処理詳細

### 窓口 GET `create`

糸・製品は今のまま（残数）。生機だけ、出す数と出す対象を変える。GETでは発注を止めない。画面の形は今どおり（待ち一覧は発注1行）。窓口では計算や0反への補正をしない。

| 場所 | 使う決まり役 | キー |
|---|---|---|
| 待ち一覧・対象発注の1つの数 | `forOrder` | `in_progress_qty_tan` |
| 明細欄の入荷可能 | `forLine` | `in_progress_qty_tan` |

待ちに出すのは、`forOrder` の入荷可能が 0 より大きい生機だけ。開始が無い生機は入荷可能が 0 なので出ない（別判定は作らない）。明細で入荷可能が 0 の行は選べない。今回入荷は「—」。

上限の本判定は、POST の `register` の中である。

### 窓口 POST の項目名

許可する項目は、今の入荷画面が送る名前である。確認用の入荷可能は input にしない。これ以外が1つでもあれば全体拒否（A／B／Dにしない）。この POST は糸・製品も同じ送信先なので、種別で許可検査を分けない。

| 画面の項目 | 名前 |
|---|---|
| CSRF | `_token` |
| 種別タブ | `type`（確認用。許可外にしない） |
| 対象の発注 | `po_id` |
| 入荷日 | `date` |
| 複数明細 | `entries`（`selected` / `po_line_id` / `qty_kg` / `qty_tan` / `qty_meters` / `rolls`） |
| 反ごと | `entries` または `rolls` の `tan_qty` / `actual_qty_m` |
| 旧形式 | `qty` / `qty_tan` / `qty_meters` / `rolls` |

`selected` が無い行は、数量に数字が残っていても登録に含めない。窓口が外してから本体へ渡す。

### 窓口 POST `store`

許可は「窓口 POST の項目名」である。数量の正しさと追加入荷可能は見ない。`StoreReceivingRequest` が全体拒否したあとに、今どおり正規化して本体へ渡す。

明細が 0 件なら、今どおり同じ入荷画面へ戻す。`register` は呼ばない。

`register` の例外（`InvalidArgumentException`）は窓口が捕まえる。今の入荷画面の赤い枠に例外の文言を出す。同じ画面に止まる。開始の A／B／D にはしない。

成功時の戻り（`code` / `message`）は今のまま。今どおり入荷一覧へ戻り、`message` を `session('success')` に載せる。

### 本体 `register`

`register` の引数と成功時の戻り（`code` / `message`）は今のままである。開始のA／B／Dには合わせない。窓口が種類を見分けて振り分ける必要は無い。

だめなときは今どおり例外（`InvalidArgumentException`）。1件でもだめなら、その入荷全体を書かない。

| いつ | 文言 |
|---|---|
| 同じ明細 ID が2行以上 | 「同じ明細を2行以上指定しないでください。」（合算しない。「N反以下」とは言わない） |
| 開始実績が無い明細がある | 「開始していない明細は入荷できません。」（「N反以下」とは言わない。上限超過の案内は出さない） |
| 追加入荷可能を超える | 「N反以下で入力してください。」N はその明細の追加入荷可能。超えた行が複数なら、行ごとに「（品番）N反以下で入力してください。」を並べる |
| 欠けなく反映できない | 「登録できませんでした。内容は変わっていません。もう一度「入荷を登録」を押してください。」入力不備にも開始の D にもしない |

糸・製品はこの判定に入らない。今の例外のままである。

生機のときの中の順：

1. DBのまとまりを始める（今どおり）
2. 発注の行を止める（追加入荷可能を登録時点で見る。生産開始と同じ）
3. 今どおり、種別と「明細がこの発注か」を見る
4. 同じ明細 ID が2行以上ないか。あれば書かない。合算しない
5. 各明細に開始実績の行があるか（実績の表を `exists`）。無い → 書かない。数量の「N反以下」としては扱わない
6. 今回入荷 ≤ 追加入荷可能。追加入荷可能は決まり役 `forLine` の `in_progress_qty_tan`。超える → 書かない。「N反以下」。本体が同じ式を書き写さない
7. 通ったら、今どおり入荷1回・入荷実績・反を書く。糸の記入係も引当減らしも呼ばない。途中で書けなければまとまりを取り消し、上の「欠けなく反映できない」一文にする

糸マスタは止めない。生産開始との同時ずれは、両方とも発注を止めるので足りる。

糸・製品は 4〜6 に入らない。今の入荷のまま動く。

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
| 決まり役 | `GreigeProductionProgress`（新規） | `forLine`（明細1行）、`forOrder`（発注1件）。数量と進捗名を返す。入口の可否は `canOpenStart`（bool） |
| 画面 | 今の発注詳細・発注一覧 | 決まり役の結果を出すだけ。計算しない。保存しない。一覧の絞り込みは「一覧の検索」に従い、通常の進捗検索には `forLine` の進捗名を使う。詳細の「生産開始」は `canOpenStart` だけを見る |
| 開始画面 GET | `GreigeProductionStartController::create` | 同じ `canOpenStart` を見る。否なら開始画面にしない。可なら決まり役の明細の数量だけ使う。進捗名は出さない |
| 入荷画面 GET | `ReceivingController::create` | 明細は `forLine`、待ち一覧と対象発注は `forOrder`。どちらも `in_progress_qty_tan` を入荷可能として使う。窓口では足さない |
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
| `in_progress_qty_tan` | 生産中（入荷可能と同じ）。累計開始 − 累計入荷が負なら、決まり役で0反を返す |
| `received_qty_tan` | 入荷済み |
| `production_progress` | 生産進捗の名前。出さないときは空文字 |
| `receiving_progress` | 入荷進捗の名前 |

`forOrder` も同じキー。見る単位が発注全体なだけである。進捗名の条件は外部設計の表。④で作り直さない。

生産中数量は、明細ではその明細の累計、発注全体では発注全体の累計で差を求め、負なら0反とする。累計開始・累計入荷や実績そのものは補正しない。生産進捗は、全量入荷を開始実績の有無より優先し、全量入荷なら `production_progress` に空文字を返す。

- 開始画面 GET：明細の数量だけ使う（発注・累計開始・開始可能＝未生産・入荷済）。進捗名は出さない
- 入荷画面 GET：明細は `forLine` の `in_progress_qty_tan`。待ち一覧と対象発注の1つの数は `forOrder` の同じキー。窓口では足さない

**単位の当て方（⑤で確定）：** 行は明細の数量に同じ条件を当てる。まとめは発注全体の数量に同じ言葉を当てる（「発注の一部だけ開始」など）。別ルールは作らない。見る単位が違うだけである。

Blade や Controller が `qty_tan` を直接足さない。

### 入口の可否 `canOpenStart`

公開は `canOpenStart(発注)`。戻りは bool。窓口は中身を書かない。

true のときだけ、発注詳細に入り口を出し、GET `create` は開始画面にする。

false のときは、発注詳細を普通に開いても、この判定を理由とするエラーは出さず、入り口だけ出さない（生機なら生産状況の欄は残す）。GET `create` は発注詳細へ戻し、「窓口 GET `create`」の共通エラーを表示する。A／B／Dにしない。

条件は外部設計「生産開始の入り口を出す条件」と同じである。次をすべて満たすとき true。

1. 発注の種類が生機
2. 発注の状態が下書きでもキャンセル済みでもない
3. `forLine` の `unstarted_qty_tan` が 0 より大きい明細が1件でもある

種類と状態は発注の値。一部入荷でも未生産が残る明細があれば可とし、キャンセル済みなら残っていても否とする。開始できる明細があるかは、決まり役の未生産を使う。未生産の足し算を窓口に書かない。

`forLine` / `forOrder` のキーは増やさない。入口の可否は bool であり、進捗名ではない。

発注詳細と GET `create` が、この判定を別々に書かない。開始の `register` からは呼ばない。POSTでは外部設計「2. 開始登録」の条件①で登録時点の状態を見る。画面を開いた後にキャンセル済みになった発注も対象外とし、登録しない。
条件①の中身と、未生産を対象に含めないことは「窓口 POST `store`」に書く。

### 一覧の検索

検索欄は今どおり1つ。列は増やさない。生機は検索時に発注状態を先に見る。通常の進捗で検索する行は決まり役 `forLine` の結果を使い、窓口では進捗を計算しない。

| 対象 | 残す条件 |
|---|---|
| 生機の下書きの行 | 選んだ言葉が「下書き」。`forLine` の進捗では当てない |
| 生機のキャンセル済みの行 | 選んだ言葉が「キャンセル」。`forLine` の進捗では当てない |
| それ以外の生機の行 | 選んだ言葉がその明細の `production_progress` または `receiving_progress` と一致 |
| 糸・製品の行 | 今どおり工程名 |

この発注状態による優先は検索だけに適用する。表示用の `forLine` / `forOrder` の結果やキーは変えない。

候補：下書き・キャンセルは今どおり残す。生機の進捗は発注済、一部生産中、生産中、未入荷、一部入荷、入荷済み。生機から外すのは織編機投入済。糸・製品は今の工程名。

「発注済」は、下書き・キャンセル済み以外の生機の生産進捗でも、糸・製品の工程でも残してよい。通常の進捗で検索する生機の行は、全量入荷なら `production_progress` が空なので、「入荷済み」で見つかり、「生産中」では見つからない。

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

**状態** `status`**：** 開始後はセレクトを出さない。今の値と同じ（hidden でも）→ 通す。状態は変えない。今の値と違う（キャンセルを含む）→ 通さない。全体を書かない。

禁止が1つでもあれば、付随も書かない。引当も触らない。

**開始前の生機：** 今の編集のまま（引当の作り直しを含む）。

**下書きの正式化（開始前）：** 状態を正式にする。引当は下書き時点の行を残す。`register` は呼ばない。

**手動工程（表示）：** 生機の編集では工程タグを出さない。開始の前でも後でも同じ。詳細・一覧の枠は残し、中身は進捗の決まり役である。

**一覧の入荷予定日とメモ（**`patchArrival`**）**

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
3. 入口の可否は決まり役 `canOpenStart` 1つ。発注詳細のボタンと GET `create` がそれを使う（上記④）
4. POST の対象は外部設計の条件①（窓口）。入口の `canOpenStart` とは別である。未生産 0 は対象外にしない（上記④）
5. 入荷 GET の入荷可能は、明細が `forLine`、発注のまとめが `forOrder`（上記④）
6. 入荷本体の上限は `forLine`。開始実績の有無は実績表の `exists`。同一明細2行は合算しない（上記④）

揃っていることの要約：

- 開始の失敗分け（A/B/D）を入荷・維持にコピーしない
- 本体の戻りはいつも配列（`kind` は `ok` / `A` / `B` / `D`）。対象外・許可外は配列にしない
- POSTの許可は `_token`、`request_id`、`lines`（`selected` / `purchase_order_line_id` / `qty_tan`）
- POST の対象は条件①。窓口が `register` の前で止める。未生産 0 と選択 0 件は対象外にしない。対象外の見せ方は決めない。A／B／Dにしない
- GETの数量は決まり役。印は開き直しだけ新しい（A／B／Dの再表示は同じ印）。同じ印の成功済みは本体 `register` の先頭（この発注×この印）。窓口では見ない
- `ok` の案内は「生産開始を登録しました。」。窓口が `session('success')` に載せる
- 引当を減らせないときは `InvalidArgumentException`（開始専用の例外は作らない）。開始の消費に備考は書かない
- 入口の可否は決まり役 `canOpenStart`。発注詳細と GET `create` が同じ判定を見る。窓口は中身を書かない。キャンセル済みは対象外。否のGETは詳細へ戻して共通エラーを出すが、詳細を普通に開いたときはこのエラーを出さない。A／B／Dにせず、可のときだけ印を発行する
- 入荷GETの入荷可能は決まり役の `in_progress_qty_tan`。明細は `forLine`、待ち一覧と対象発注は `forOrder`。失敗は例外の一文（A/B/Dにしない）
- 入荷 POST の許可は `StoreReceivingRequest`。今の入荷画面が送る項目。種別で分けない。許可外は 403。A／B／Dにしない
- 入荷本体の追加入荷可能は `forLine`。開始実績の有無は実績表に行があるか。同じ明細が2行なら合算せず止める
- 入荷の反映できない一文は「登録できませんでした。内容は変わっていません。もう一度「入荷を登録」を押してください。」`kind` は使わない
- 入荷の成功先は今の入荷一覧。`message` は今どおり入荷番号付き
- 決まり役の戻りは `forLine` / `forOrder` の同じキー。一覧検索は生機が進捗名、糸・製品が工程
- 開始後の付随は依頼先・出荷先・発注日・納期・入荷予定日・メモ。`status` の変更と工程は通さない
- 一覧の `patchArrival` は入荷予定日とメモ。開始後も通す
- 同時の在庫不足は、止めたあと機能3でB。4でDにしない
- 必要量は明細の `meters_per_tan`、合算してから小数第3位
- 必要kg が実在庫以下なら足りる（同量は足りる）。丸め後 `0.000` は D（B にしない）
- B の合計・不足量は判定用の必要kg。品番別は丸め前。品番別の足し算と合計列のずれは許す
- 消費の親は登録1回。`reference_type` は `greige_production_start`（DBの外部キーではない）
- 糸増減の重複制約は、生産開始の消費では糸ごとに1件を許し、糸入荷では従来どおり入荷明細ごとに1件だけを許す
- 入荷と開始実績の間に外部キーは無い。上限は計算

---

# 実装に入るとき

順の目安：表の作成・糸増減の重複制約の置き換え → 決まり役（入口の可否と数量。進捗名の画面反映は後でも可） → 開始の窓口と本体 → 入荷の上限 → 詳細・一覧の進捗表示 → 発注編集の止め。

本文書は詳細設計である。実装は別作業である。
