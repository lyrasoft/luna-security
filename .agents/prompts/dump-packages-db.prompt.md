- 將本專案內 vendor 內的所有 windwalker packages ，只要是有 DB 定義的，都印出 DB Schema 檔案
  - 大多數可能都放在 `lyrasoft/` 下面
- 執行以下指令
  ```bash
  php windwalker db:yaml --pkg {package name 1} --pkg {package name 2} --output {output folder path} --def-lang=zh-TW
  ```
- 可以一次找齊所有 packages 的名稱統一印出到同一個資料夾。
- 預設的目標目錄放在 `tmp/schemas/` 下面
- 在同一個目錄放上 `README.md`，用 `- [package name](./{package name}.yml) - {套件介紹}` 連結到各個 package 的 schema 檔案。
  - 格式請參考下面範例
  - 套件介紹可以從各個 package 的 README 或 composer.json 內查找

## README 範本

```md
# LYRASOFT Packages Db Schemas

- [lyrasoft/action-log](./DbSchema-lyrasoft-action-log.yml) - 介紹文字
- [lyrasoft/attachment](./DbSchema-lyrasoft-attachment.yml) - 介紹文字

## 各套件資料表總覽

- `lyrasoft/action-log` 
  - `action_log`: 表格功能說明

```
