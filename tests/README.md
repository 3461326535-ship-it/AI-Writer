# 测试

所有测试只应指向临时数据库/临时 WordPress；不要在生产站点运行会写数据的测试脚本。

## 本地纯 PHP 检查

```bash
php tests/run.php
```

不需要 WordPress 或扩展，覆盖结构化内容校验、证据最小化、HTML 安全、DOM 内链以及 Provider Key 轮换。

## MySQL 仓库/账本集成测试

准备一个一次性数据库，设置 `AIW_TEST_DB_HOST / USER / PASS / NAME` 后运行：

```bash
php tests/db-integration.php
```

覆盖 schema 创建与列/索引校验、active_key 幂等、任务 claim/租约/恢复/重试/取消、预算 park、API 账本与费用计算。

## 隔离 WordPress 全链路测试

在一次性 WordPress 根目录（必须复制核心文件，不要用指向生产站的 PHP 符号链接）安装并激活本插件后：

```bash
AIW_WP_ROOT=/path/to/disposable/wp php tests/wp-smoke.php
```

脚本通过 WordPress `pre_http_request` 拦截请求、不访问真实 AI API。它会创建测试产品、分组、任务和草稿，因此只可用于一次性测试库。

分类产品源模式还有一个独立回归脚本（可在 `wp-install.php` 后直接运行）：

```bash
AIW_WP_ROOT=/path/to/disposable/wp php tests/wp-category-fallback.php
```

## v2.7 → v2.8 升级测试

在一次性 WordPress 中先复制旧插件、运行 `tests/wp-upgrade-seed.php`，再替换为新插件并运行：

```bash
AIW_WP_ROOT=/path/to/disposable/wp php tests/wp-upgrade-smoke.php
```

验证旧数据保留、旧 schedule 时间转 UTC、token 哈希化、默认发布状态收紧、旧文章回填组 ID、模型补全 Provider 及新表创建。
