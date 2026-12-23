# 媒体池配置

分组任务入队时会从本组配置的媒体池选定并冻结一个图片附件和一个视频，写入任务 `config_snapshot.media_selection`。文章重试沿用同一快照；旧任务、未配置媒体池的任务和非分组任务继续使用产品自身媒体。

## 图片池

- `image_source_mode`（每个分组）
  - `product`（默认）：继续使用产品自身的 ACF 图片。
  - `wpmf_model`：从 WP Media Folder 的型号文件夹轮换选图。
- `image_folder_fallback`（每个分组，默认开启）：型号文件夹为空、附件不可用或读取失败时回退产品自身图片。

这两个字段位于 `lisun_ai_writer_groups`，在「分组与定时」卡片中修改并自动保存。数据库 2.10.0 新增列时，把 upgrade 前全站的 `image_source_mode` / `image_folder_fallback` 一次性复制到已有分组（demo1 已选的 `wpmf_model` 因而保留在 ZY-3 组），随后从全局设置中移除。新分组使用表默认值 `product` / 回退开启；在全站「设置 → 媒体来源」不再提供图片池选择。

已实现：使用 WP Media Folder 的 `wpmf-category` 分类，按产品的 `product-no` 型号精确匹配同名文件夹，只从匹配到的图片附件中选图。只接受 JPEG/PNG/WebP/GIF、宽高至少 200px 的图片；PDF 证书、图标不会入池。若标题/文件名明确写的是直接后缀变体（例如 ZY-3 文件夹里的 ZY-3S），且没有同时出现 ZY-3，则排除；未写型号的受控细节图仍保留。demo1 的 ZY-3 文件夹共 10 个附件，筛选后为 8 张图片（排除 PDF 证书和 ZY-3S 图）。

## YouTube 视频池

- `youtube_api_key`（默认空）：YouTube Data API Key。后台只保存设置，不回显完整内容；留空提交保留原 Key，输入新值则替换。
- `youtube_rotation_enabled`（默认关闭）：视频 playlist 轮换的全站总开关。
- `youtube_video_fallback`（默认开启）：API 未配置、调用失败或列表为空时回退产品自身视频。

**每个 AI-Writer 分组配置一个自己的 `youtube_playlist`**（`lisun_ai_writer_groups.youtube_playlist`，数据库版本 2.9.0 新增）。在「分组与定时」卡片中填写 YouTube playlist URL 或 ID，修改后自动保存。每个分组的产品共同使用本组 playlist；留空的分组继续使用产品自身视频。

已实现：解析 playlist URL/ID，通过 YouTube Data API v3 分页读取 `playlistItems`，再用 `videos.list` 验证公开/未列出、可嵌入且处理完成；不可嵌入、私享、失败和空列表会被排除。成功结果缓存 30 分钟，失败负缓存 5 分钟；缓存键包含 Key 的 SHA-256，不保存明文 Key。保留现有 poster-only、click-to-play shortcode，不在前端嵌入整个 playlist。WPAuto Pro 5.5.1 的“按 campaign 取未使用视频”思路已参考，但这里使用随机洗牌袋。

全站只保留共享的 API Key、轮换总开关、视频回退，在后台「设置 → 媒体来源」保存；每个分组的图片来源、图片回退和 playlist 在「分组与定时」中保存。

## 轮换与可追踪性

- 每个分组+型号（图片）或分组+playlist（视频）保存一个 `lisun_ai_writer_media_rotation` 状态：每轮随机打乱全部候选，逐个取用，一轮用完前不重复；删除/移除的候选项下次自动剔除。新周期重新洗牌。
- 如果存在其他候选，第一轮优先避开产品原来的固定图/视频，并把它放回袋尾；只有一个候选时正常使用它。
- 选择在 `Job_Service::enqueue_next_for_group()` 内取得同一把 admission lock 后完成并冻结，避免并发重复消费。快照除附件 ID、alt/caption 外还冻结当次的 `fallback_allowed`。预算拒绝、worker 关闭、活动任务去重发生在真正入队前；若上游最终未生成文章，已预留的候选不退回，以免失败任务反复占用同一项。
- 执行或重试时还会检查冻结附件是否仍存在、仍为图片附件；若它在入队后消失，按快照里的 `fallback_allowed` 处理：允许回退则使用原产品图并记为 `product_fallback`（原因 `attachment_unavailable`）；禁止回退则记为 `none`，正文和封面都不出图，不能让原产品图悄悄补上。
- 文章写入 `_lisun_media_image_source`、`_lisun_media_image_id`、`_lisun_media_video_source`、`_lisun_media_video_id`、`_lisun_media_playlist_id`、回退原因和选择时间。`wpmf_model` / `youtube_playlist` 表示实际选池成功；`product` 表示池未启用或未配置；`product_fallback` 表示已尝试但池不可用，记录原因后用了旧媒体；`none` 表示回退已关闭且没有可用池媒体。审计按执行后的真实结果写：只有实际使用了 `wpmf_model` 附件才写 `_lisun_media_image_id`；冻结附件失效时只把原 ID 写到 `_lisun_media_image_requested_id`，不会继续把已删除附件报成已选图。
- 图片的 alt 和红色 caption 取自实际选中的附件（alt 优先，其次附件标题；caption 优先附件说明），只有原产品图才使用型号+产品名。选中附件同时作为文章正文图、WordPress 特色图以及 news 主题的 `news-image` 封面，不会出现正文换了新图而列表/页头仍是旧图。图片仍链接产品页；视频仍通过 `[lisun_ai_video]` 渲染。
