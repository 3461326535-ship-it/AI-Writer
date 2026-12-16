# LISUN AI Writer 2.8.0 升级与回滚说明

2.8.0 是一次行为变更较大的可靠性升级。先在 staging 或数据库副本验证，再升级生产站点。

## 升级前

1. 备份 `wp-content/plugins/lisun-ai-writer/`、插件选项 `lisun_ai_writer_settings`，以及三张旧表（groups / group_products / logs）。不要将 API Key 输出到工单或聊天记录。
2. 在生产中暂时不要把“worker_enabled”当作已存在；这是新版本设置。升级完成、检查无异常前不要手工触发调度。
3. 旧的外部 Cron 是 `GET ...?token=xxx`，升级后停用；提前准备新的请求方式（见下）。

## 升级后检查

- 首次加载后台/init 时自动执行版本化数据库迁移，新增 `lisun_ai_writer_jobs` 和 `lisun_ai_writer_api_calls`，分组表增加周期/UTC 调度字段。
- 旧的 `default_status=publish` 会迁移为 `draft`。**自动生成只创建待审草稿，发布必须由有发布权限的人在 WordPress 编辑器完成。**
- 旧的 `external_cron_token` 会转为 SHA-256 哈希并从原始选项清除；旧 GET URL 不再可用。
- 旧的分组模型选择若能唯一匹配提供商，会自动补上 `ai_provider`；无法确定的模型会被清空，需要在分组页重选 Provider + Model。
- 管理员自动获得 `manage_lisun_ai_writer` 和 `generate_lisun_ai_articles` 能力；Contributor 只有 `edit_posts`，无法入队、改调度或发布。
- 设置页的密钥输入不再回显已有 Key；留空即保持不变。

## 新的外部 Cron

在 **AI Writer → 设置 → 外部 Cron** 点击“生成随机 Token”并保存。页面只显示一次新 Token，之后数据库只保留哈希。

```bash
curl -X POST \
  -H "Authorization: Bearer YOUR_NEW_TOKEN" \
  https://example.com/wp-json/lisun-ai/v1/cron/run
```

端点只负责把到期分组加入队列并快速返回 202；生成由 WP-Cron 的单任务 worker 执行（可接入真实系统 Cron 触发 WP-Cron）。Token 放 `X-Lisun-Cron-Token` header 也可。不要把 Token 放到 URL。

## 预算与观察

- 建议在设置里先填写日/月预算（CNY）和日/月任务上限；0 表示不限制。达到限制后，调度不再入队、API 调用在发请求前被拦截。
- 旧的“每个 Provider 每百万 Token 单价”只作为兼容估算。要按模型精确估算，可在选项 `pricing_rules` 中配置，例如：

```php
// 单位：人民币 / 1M tokens
$settings['pricing_rules'] = array(
    'openai' => array(
        'gpt-4o-mini' => array('input' => 0.15, 'output' => 0.60),
    ),
);
```

- “生成任务”页可查看排队/运行中/等待重试/失败/已成功，手动重试或取消失败任务。失败任务会保留占用，不会每 10 分钟无限重试。
- 仪表盘的成功/失败来自任务表，Token/错误率/成本来自 API 调用账本；不再按日志行数猜测。

## 回滚（仅在出现严重问题时）

1. 在设置里取消“允许处理生成任务”，并删除系统 crontab 中新外部 Cron 的调用。
2. 恢复旧插件目录（v2.7.0 基线提交 `6f74851`）。
3. 若需要恢复旧的发布方式/外部 Cron，再恢复备份的选项；新表可保留供调查，旧插件不会读取它们。
4. 回滚后不要继续让 v2.8 的 worker 处理已入队的任务；恢复新版本前先检查 `lisun_ai_writer_jobs` 中 queued/retry_wait 的遗留任务，必要时标记 failed 或取消。
