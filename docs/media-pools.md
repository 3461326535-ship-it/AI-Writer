# 媒体池配置

本阶段只落地配置保存，不改变现有文章的媒体输出；旧方式仍是默认，并且会在媒体池不可用时作为回退。

## 图片池

- `image_source_mode`（每个分组）
  - `product`（默认）：继续使用产品自身的 ACF 图片。
  - `wpmf_model`：预留给 WP Media Folder 的型号图片池轮换。
- `image_folder_fallback`（每个分组，默认开启）：型号文件夹为空、附件不可用或读取失败时回退产品自身图片。

这两个字段位于 `lisun_ai_writer_groups`，在「分组与定时」卡片中修改并自动保存。数据库 2.10.0 新增列时，把 upgrade 前全站的 `image_source_mode` / `image_folder_fallback` 一次性复制到已有分组（demo1 已选的 `wpmf_model` 因而保留在 ZY-3 组），随后从全局设置中移除。新分组使用表默认值 `product` / 回退开启；在全站「设置 → 媒体来源」不再提供图片池选择。

预期实现：使用 WP Media Folder 的 `wpmf-category` 分类，按产品的 `product-no` 型号匹配同名文件夹，只从匹配到的附件 ID 池中选图。demo1 核对时已确认 `wpmf-category` 为层级分类，WP Media Folder 已启用 taxonomy 模式（`wpmf_use_taxonomy=1`），媒体上传路径不变。具体轮换与缓存接入在下一阶段实现；未接入前，即使保存了 `wpmf_model`，生成仍使用旧媒体。

## YouTube 视频池

- `youtube_api_key`（默认空）：YouTube Data API Key。后台只保存设置，不回显完整内容；留空提交保留原 Key，输入新值则替换。
- `youtube_rotation_enabled`（默认关闭）：视频 playlist 轮换的全站总开关。
- `youtube_video_fallback`（默认开启）：API 未配置、调用失败或列表为空时回退产品自身视频。

**每个 AI-Writer 分组配置一个自己的 `youtube_playlist`**（`lisun_ai_writer_groups.youtube_playlist`，数据库版本 2.9.0 新增）。在「分组与定时」卡片中填写 YouTube playlist URL 或 ID，修改后自动保存。每个分组的产品共同使用本组 playlist；留空的分组继续使用产品自身视频。

预期实现：每个分组用己方维护的 YouTube playlist 作为候选池；读取 `playlistItems` 后缓存，按一轮内不重复的顺序轮换。每篇创建时选定并记录一个视频 ID，重试沿用；继续使用现有的 poster-only、click-to-play 渲染，不在前端嵌入整个 playlist。WPAuto Pro 5.5.1 的实现已核对：它从 playlist 顺序取第一个未使用视频（不是随机），按 campaign 记录已用 ID；它直接输出 iframe，前端方式不照搬。

全站只保留共享的 API Key、轮换总开关、视频回退，在后台「设置 → 媒体来源」保存；每个分组的图片来源、图片回退和 playlist 在「分组与定时」中保存。
