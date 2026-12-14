# Hermes Polylang Auto Linker

**WordPress plugin that links Polylang translation groups over REST.** Create and publish every language version first, then send one explicit language → post-ID map. The plugin validates everything, locks, saves via Polylang's public API, and reads the group back before saying yes.

- Admin-only (`manage_options` + per-post `edit_post`) · fail-closed · no guessing from titles/slugs · no content rewrites
- Pure PHP, no external calls, no telemetry, no tables, no cron · GPL-2.0-or-later
- Requires WordPress 6.8+ and Polylang Free 3.9.x
- Built for automated multilingual publishing (REST-first workflows, headless/CMS pipelines)

Author's site: [1xbetpicks.com](https://1xbetpicks.com) — multilingual football/NBA guides in 11 languages. ·
[中文说明](#中文说明) below.

## Why this exists

Polylang Free has no REST route to link translations. Publishers automated with the REST API end up opening the editor's Languages box by hand for every post.
This plugin closes that gap with one deliberate contract: **you state the complete map, it refuses anything incomplete or conflicting.**

## Install

1. WordPress admin → Plugins → Add New → Upload Plugin → upload the zip from [Releases](../../releases), then Activate. (Or clone this repo into `wp-content/plugins/hermes-polylang-auto-linker`.)
2. Confirm Polylang is active.
3. Call with an administrator **Application Password** (Users → Profile → Application Passwords; Basic auth over HTTPS). No `wp-admin` session needed.

## Usage

### Posts — `POST /wp-json/hermes-polylang/v1/link`

```http
POST /wp-json/hermes-polylang/v1/link
Content-Type: application/json
```

```json
{
  "source_post_id": 1111,
  "translations": { "en": 1111, "fr": 1112, "de": 1113 }
}
```

### Pages — `POST /wp-json/hermes-polylang/v1/link-page`

Same shape with `source_page_id`. Pages whose language is unset and which are not yet in any group get their language assigned from your map first (`pll_set_post_language()`); grouped pages with a mismatched language are rejected.

Rules for both endpoints:

- The map must cover **every configured language exactly once** (validated via `pll_languages_list()`); `source_*_id` must be the default-language entry.
- Every target must exist, be **published**, have the right type (`post` vs `page`) and, for posts, the right language already.
- The caller must be able to edit every target, and no target may already belong to a different translation group.
- Re-submitting an already-linked group returns `already_linked: true` (idempotent).

Example IDs above are placeholders. The eleven-language example in the Chinese section shows the full-map shape.

## Safety & concurrency

- One site-scoped MySQL/MariaDB advisory lock serializes linking (low-frequency op). `409 hermes_pll_group_busy` → resend the same request.
- `503 hermes_pll_lock_lost` → read the group back before retrying; a dropped connection can leave a partial state, and the response tells you what to check (`current_languages` on page requests).
- Every success appends one audit line to the PHP error log: source ID, language count, user ID. Nothing else is logged.
- Manual `wp-admin` edits do not take this lock. Sequence admin edits around automated linking instead of racing them.

## Tests

```bash
php -l polylang-auto-linker.php
php tests/test-linker.php   # 72 stub assertions: validation, conflicts, permissions, lock, readback
```

Stub-based unit tests (WordPress/Polylang functions are faked). After deploying, still verify one real group end-to-end (REST call → `hreflang` in rendered HTML).

## License

GPL-2.0-or-later. See `LICENSE`.

---

## 中文说明

## 功能

提供管理员专用的 JSON REST 接口。发布流程先创建并发布所有语言版本，再把明确的「语言代码 → 内容 ID」映射提交给插件；插件校验后调用 Polylang 官方公开 API 建立翻译组。`/link` 专用于标准文章，`/link-page` 专用于页面。插件不会根据标题、摘要或相似内容猜测关系，也不会改写正文。

**边界：插件本身不监听 WordPress 发布事件，不创建内容，也不能自行发现哪些项目互为翻译。**只有在发布流程收齐完整 ID 映射并调用相应接口时，关系才会建立。发布流程收齐全部语言版本后调用一次即可；其他后台用户或外部系统独立发文，不会被本插件自动关联。

## 安装

WordPress 后台：**插件 → 安装插件 → 上传插件**，上传插件压缩包并启用（或克隆本仓库到 `wp-content/plugins/hermes-polylang-auto-linker`）。REST 接口安装后才会出现。安装后，发布流程可用现有管理员应用密码调用，不需要网页后台登录来逐篇关联。

## 自动化发布流程

1. 通过 WordPress REST API 创建并发布各语言文章。创建请求带 `?lang=<语言代码>` 在部分 Polylang Free 版本上会生成对应语言路径；其他站点/版本应先单独验证，不要假定同样有效。
2. 收齐所有已配置语言的已发布文章 ID（语言代码取自 `pll_languages_list()`，本插件要求映射覆盖全部已配置语言，各一个 ID）。下文示例用 11 个占位语言代码仅说明格式。
3. 发布流程自动调用下方接口一次，提交完整映射；用户不需要手动打开 Polylang 翻译框。

```http
POST /wp-json/hermes-polylang/v1/link
Content-Type: application/json
```

```json
{
  "source_post_id": 1111,
  "translations": {
    "en": 1111,
    "zh": 1112,
    "ko": 1113,
    "id": 1114,
    "es": 1115,
    "fr": 1116,
    "vi": 1117,
    "th": 1118,
    "ja": 1119,
    "ar": 1120,
    "sw": 1121
  }
}
```

上例 ID 为占位符，仅用于展示请求格式；再次提交同一组会返回 `already_linked: true`。实际调用填入你的真实已发布文章 ID。

成功响应包含 `linked: true`、`source_post_id` 和经 Polylang 回读确认的映射。接口要求管理员权限，并逐篇核对：文章已发布、文章类型为普通文章、Polylang 语言与映射键一致、调用账号有权编辑、默认语言文章 ID 等于 `source_post_id`、所有已配置语言各有唯一文章，且不会覆盖组外已存在的翻译关系。

### 页面翻译组

```http
POST /wp-json/hermes-polylang/v1/link-page
Content-Type: application/json
```

```json
{
  "source_page_id": 100,
  "translations": {
    "en": 100,
    "zh": 101,
    "ko": 102,
    "id": 103,
    "es": 104,
    "fr": 105,
    "vi": 106,
    "th": 107,
    "ja": 108,
    "ar": 109,
    "sw": 110
  }
}
```

示例 ID 仅用于说明格式。调用方必须显式提供每种当前配置语言各一个已发布页面，默认语言页面 ID 必须等于 `source_page_id`。插件只接受 `page`，并逐页检查编辑权限与现存翻译组。若页面的当前语言与映射键不同，只有当它尚未属于多页翻译组时，插件才会用 Polylang 公开 API `pll_set_post_language()` 按明确映射设置语言；再调用 `pll_save_post_translations()` 并回读完整关系。页面已在其他翻译组内、内容类型/状态/映射不符或权限不足时会失败关闭，不会覆盖关系。操作与文章接口共用单个站点级锁；页面语言逐项修改前后都会核验锁，修改后会重新校验页面与翻译组冲突，再调用关联 API。该锁只序列化使用本插件的请求，不覆盖后台人工编辑；语言赋值与翻译组保存不是单个数据库事务，异常时可能留下部分页面语言标记但不建立翻译组。若报错，先检查响应中的 `current_languages`（如有）并从 Polylang 回读，解决冲突后再重试完整映射；锁丢失后不会继续修改其余页面。

## 失败与安全边界

- 少语言、重复 ID、未发布、权限不足或已有冲突翻译组时返回错误，不进行猜测或覆盖。页面接口仅允许对仍未关联的单页设置目标语言；文章接口要求文章语言预先正确。
- 所有关联请求共用当前站点范围的单个 MySQL/MariaDB 命名锁；这会串行化翻译组写入，但该操作低频，避免跨组共享译文竞态，也不依赖同一连接同时持有多个命名锁。`hermes_pll_group_busy`（409）可在冲突消失后重试同一请求。
- 若收到 `hermes_pll_lock_lost`（503），先从 Polylang 回读页面语言和整组关系再决定是否重试；连接可能在保存期间中断，页面语言可能部分更新，关系也可能已写入或只完成一部分。页面关联前会再次校验当前映射，但外部后台编辑不遵守插件 advisory lock，无法消除校验与保存之间极短的并发窗口。若数据库不支持单个命名锁，接口失败关闭，不使用无锁写入。
- 本插件不会迁移或改写已由 Polylang 后台建立的翻译组关系。

## 运行负载与缓存

- 不在前台模板或普通页面请求中运行文章扫描；没有定时任务、队列、外部服务或建表操作。只有收到一次管理员 `POST /link` 时才校验并关联。
- 一次新关联只申请/释放一个站点级锁，锁归属在保存前后各用一条查询确认；另有两轮文章校验及 Polylang 写入/回读。成本集中在每个翻译组的一次性请求，不随访客页面浏览重复发生。
- 插件不主动清页面缓存。关联后应核对绕缓存页面的 `hreflang` 与切换器；若普通访问仍旧，再按站点现有缓存流程清缓存并复验。

## 本地测试

```bash
php -l polylang-auto-linker.php
php tests/test-linker.php
```

本地测试用 WordPress/Polylang 函数替身覆盖接口校验、组冲突、权限、锁和回读；不是连接真实 WordPress 数据库的集成测试。部署后仍须在目标站点实测 REST 请求和前端 `hreflang`。
