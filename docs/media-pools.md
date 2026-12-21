# 媒体池配置

本阶段只落地配置保存，不改变现有文章的媒体输出；旧方式仍是默认，并且会在媒体池不可用时作为回退。

## 图片池

- `image_source_mode`
  - `product`（默认）：继续使用产品自身的 ACF 图片。
  - `wpmf_model`：预留给 WP Media Folder 的型号图片池轮换。
- `image_folder_fallback`（默认开启）：型号文件夹为空、附件不可用或读取失败时回退产品自身图片。

预期实现：使用 WP Media Folder 的 `wpmf-category` 分类，按产品的 `product-no` 型号匹配同名文件夹，只从匹配到的附件 ID 池中选图。demo1 核对时已确认 `wpmf-category` 为层级分类，WP Media Folder 已启用 taxonomy 模式（`wpmf_use_taxonomy=1`），媒体上传路径不变。具体轮换与缓存接入在下一阶段实现；未接入前，即使保存了 `wpmf_model`，生成仍使用旧媒体。

## YouTube 视频池

- `youtube_api_key`（默认空）：YouTube Data API Key。后台只保存设置，不回显完整内容；留空提交保留原 Key，输入新值则替换。
- `youtube_rotation_enabled`（默认关闭）：预留给视频 playlist 轮换。
- `youtube_playlist_map`：每行一条 `产品型号=YouTube playlist URL 或 ID`，例如 `LSG-1800B=https://www.youtube.com/playlist?list=...`。未配置的型号继续使用产品自身视频。
- `youtube_video_fallback`（默认开启）：API 未配置、调用失败或列表为空时回退产品自身视频。

预期实现：每个型号用己方维护的 YouTube playlist 作为候选池；读取 `playlistItems` 后缓存，按一轮内不重复的顺序轮换。每篇创建时选定并记录一个视频 ID，重试沿用；继续使用现有的 poster-only、click-to-play 渲染，不在前端嵌入整个 playlist。WPAuto Pro 5.5.1 的实现已核对：它从 playlist 顺序取第一个未使用视频（不是随机），按 campaign 记录已用 ID；它直接输出 iframe，前端方式不照搬。

这些配置在后台「设置 → 媒体来源」保存。当前 demo1 默认值保持 `product`、无 Key、轮换关闭；拿到 Key 后直接在该页填入即可。
