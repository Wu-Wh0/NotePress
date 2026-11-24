# NotePress

[English](README.md) | 简体中文

在 Obsidian 中写作，分别预览本地笔记和已保存的 WordPress 工作稿，确认后发布到原文章。

**稳定配对版 0.3.5** 由 Obsidian 桌面插件和 WordPress 插件组成。导入并关联 Markdown 工作稿，在 Obsidian 粘贴截图，核对改动后交回。发布前可以在两端预览已保存的工作稿。

- [Obsidian 安装包](https://github.com/Wu-Wh0/NotePress/releases/download/0.3.5/notepress.zip)
- [WordPress 安装包](https://github.com/Wu-Wh0/NotePress/releases/download/0.3.5/notepress-wordpress.zip)
- [SHA-256 校验清单](https://github.com/Wu-Wh0/NotePress/releases/download/0.3.5/SHA256SUMS.txt)与[发行说明](https://github.com/Wu-Wh0/NotePress/releases/tag/0.3.5)

按[安装两个插件](#安装两个插件)和[写作与发布](#写作与发布)开始使用。GitHub 下载可能需要登录。

## 旧版单向发布与迁移

0.2.0 使用 Obsidian 桌面插件和 WordPress 原生 HTTPS REST API 单向发布。以下安装及发布步骤适用于该版本。已有安装可参考[从 0.1.0 升级](#从-010-升级)，或[安装两个插件](#安装两个插件)中的 0.2.0 升级说明。

## 能做什么

- 本地博客样式预览，显示公式、表格、代码和文章引用的图片。
- 明确点击后发布或更新同一篇文章，读回远端结果后才提示成功。
- 检查远端修改冲突，保守处理无法确认的写入结果。
- 通过明确确认，恢复已发布笔记改名或移动后的文章关联。
- 简体中文和英文界面，以及可选的本地预览 CSS。

0.2.0 不是双向同步工具。文章以 Obsidian 笔记为源，预览也不会逐像素复刻所有 WordPress 主题。此版本不能覆盖站点 Markdown 工作台保护的文章。

## 使用条件

- **Obsidian 桌面版 1.11.4 或更新版本**，暂不支持移动端。
- 可通过 HTTPS 访问的 WordPress 站点，已启用 REST API 和应用程序密码。
- 具有发布文章、上传文件权限的 WordPress 作者账号。

插件目前尚未上架 Obsidian 社区插件市场。

## 安装

### 手动安装

1. 使用有权 GitHub 账号登录，从 NotePress [发布页](https://github.com/Wu-Wh0/NotePress/releases)下载 `notepress.zip`，或分别下载 `main.js`、`manifest.json`、`styles.css`。
2. 将三个文件直接放到 `<Vault>/.obsidian/plugins/notepress/`，解压后不要多套一层文件夹。若使用自定义 Obsidian 配置目录，请用该目录替换 `.obsidian`。
3. 重启 Obsidian，在「设置 → 第三方插件」中启用 NotePress。

### 已发布插件的可选 BRAT 安装

如果已使用 [BRAT](https://github.com/TfTHacker/obsidian42-brat)，仓库填写 `Wu-Wh0/NotePress`。BRAT 下载同样受私有仓库访问权限限制；无法访问时使用手动安装。不要将 GitHub token 填进 NotePress 设置。BRAT 是可选工具，不是配对产品的使用前提。升级前阅读发布说明，0.1.0 先迁移，不要同时启用两个版本。

## 首次发布

1. 打开 NotePress 设置，选择「简体中文」或「English」，默认中文。
2. 填写 WordPress 的 HTTPS 站点根地址和作者用户名。
3. 通过 Obsidian 安全存储选择应用程序密码，再点击「测试连接」。
4. 打开一篇 Markdown 文章，运行「打开博客预览」，处理预览中的提示。
5. 点击「发布文章」。结果核对成功后，通过「查看文章」打开博客上的成稿。

发布后的修改仍留在本地，直到你点击「更新文章」。插件使用记录中的原文章 ID，不会另建一篇。切换界面语言不会翻译文章，也不会改变连接设置。

### WordPress 应用程序密码

应用程序密码允许插件以你的 WordPress 作者身份上传图片、发布和更新文章。它不是网站登录密码，可以单独撤销；它使用该账号已有的权限，并不额外限制为某个插件专用权限。

1. 在 WordPress 后台打开「用户 → 个人资料 → 应用程序密码」，为 Obsidian 创建一条。生成的密码只显示一次。
2. 在插件的「应用程序密码」选择器中，将密码保存到 Obsidian 安全存储并选中。名称只是本地标签，可以自定；保存本地秘密不会在 WordPress 创建密码。插件配置只保留引用，不保存密码值。
3. 填写对应站点和用户名，点击「测试连接」。不要把密码发到聊天、写进笔记、URL 或日志。
4. 停用时，在同一 WordPress 页面撤销这条应用程序密码。只删除 Obsidian 中的秘密不会撤销服务端权限。找不到入口时，检查 WordPress 版本、HTTPS 和站点是否允许应用程序密码。

设置页也提供了可展开的简短说明。

## 从 0.1.0 升级

0.1.0 的名称是「博客发布」，ID 为 `wordpress-publisher`；NotePress 0.2.0 的 ID 为 `notepress`。此次 ID 变更需要一次本地迁移，BRAT 安装本身不会迁移旧插件的数据。

**必须保留整个旧插件目录，包括 `data.json` 和 `journal/`。**其中有连接引用和发布关联；丢失 journal 可能让已发布文章被误认成未发布。

迁移前先完成或核对尚未确定结果的发布，并关闭 Obsidian。将旧插件目录和 `community-plugins.json` 的恢复副本保存在活跃插件目录之外。把 `plugins/wordpress-publisher/` 改名为 `plugins/notepress/`，只用新版替换三个安装文件，然后在 `community-plugins.json` 中将启用 ID `wordpress-publisher` 替换为 `notepress`。保留其他插件 ID 和已有数据文件。

如果两个目录已经同时存在，请先停止并处理冲突，不要合并 journal，也不要同时启用两个版本。重启后，核对连接设置及一篇已发布文章的关联，再点击发布或更新。迁移完成后，可将仓库加入 BRAT，接收后续更新。

## 支持的内容

| 内容 | 处理方式 |
| --- | --- |
| Markdown 段落、标题、列表、表格、代码 | 支持 |
| 行内和块公式 | 本地 KaTeX 预览，发布正文使用原生 MathML |
| Obsidian 图片嵌入、Markdown 图片 | 只上传文章实际引用且能准确定位的本地图片 |
| 双链 | 转为带标记的显示文字，不公开目标笔记或 Vault 路径 |
| 笔记属性 | 不进入发布正文 |
| 非图片笔记嵌入、动态插件查询、原始 HTML、隐藏 Obsidian 注释 | 阻断发布；代码中的字面注释分隔符保持原样 |
| 远程图片、路径歧义图片 | 不自动下载或猜测，提示你修正引用 |

旧站图片 URL 或根相对 `/images/` 路径，需要你主动将图片放到 Vault 附件中并修改引用。插件不会自动迁移或下载这些图片。

### 本地预览标题位置

在 **设置 → NotePress → 本地预览标题位置** 选择 **文章区顶部** 或 **文章区底部**，可将标题放进本地预览文章容器内的独立区域。选回 **默认** 即恢复原结构。两种可选布局都可用 Vault CSS 设置 `article > header`、`article > footer` 和 `.article-body` 的样式。此设置仅影响本地预览。

### 本地预览 CSS

在 Vault 中创建 `styles/blog.css`，写入下面的示例。打开 **设置 → NotePress → 本地预览 CSS**，填写 `styles/blog.css`，再运行 **打开博客预览** 查看浅紫色背景和文章左侧边线。清空设置即可恢复内置样式。保存 CSS 文件后本地刷新，文件缺失或无效时退回内置样式并显示提示。

```css
body {
  background: #f4e5f5;
  color: #3d2045;
}

article {
  max-width: 36rem;
  border-inline-start: 4px solid #8a4b93;
  padding-inline-start: 1rem;
}
```

Vault CSS 仅影响 Obsidian 本地预览，包括待交回编辑。站点预览、工作稿和发布正文均独立于该文件。WordPress 的模板与全局样式单独配置，见[单篇模板示例](wordpress/README.md#custom-single-post-template)。

文件必须位于 Vault 内，不隐藏、不通过链接指向其他位置，大小不超过 128 KiB。不支持外部资源引用（`@import`、`url()`、`image-set()`）、CSS 转义字符及 `<`。插件内置的离线公式字体仍可用。

## 恢复与发布边界

### 笔记改名或移动

运行「恢复已发布文章关联」，确认原来的 Vault 相对路径；原路径必须已不存在。恢复要求同站点、同作者的完整本地已发布回执，插件会读回准确的远端文章后再恢复关联。

恢复操作不会发布、上传、修改 Markdown 或另建文章。请先核对预览，再单独点击「更新文章」。如果是在 Obsidian 关闭期间移动了笔记，或冷启动后发现关联缺失，请在发布前恢复关联：标题和正文不能证明文章身份，插件不会扫描 Vault 来猜测。

### 写入结果不确定或远端发生变化

写入结果不确定时，若界面提供「核对结果」，请先使用它。不要删除发布 journal 或反复点击发布来强行重试。远端文章已经变化时，插件会阻断覆盖。

已知 ID 的草稿与最终文章写入可以通过准确读回核对。新文章创建使用临时关联 slug 支持只读核对，但客户端生成 ID 不等于 WordPress 提供了幂等保证。早期无关联锚点的创建记录、结果不确定的图片上传仍需人工核对。

WordPress 原生 REST 不提供原子事务或比较后写入保证。远端修改仍可能发生在基线读取之后；图片也可能在文章发布前就可通过公开地址访问。过滤导致实质内容损失或读回不匹配时，插件会阻断完成，不会静默提示成功。

<details>
<summary>技术恢复边界</summary>

- 只有唯一且严格核对通过的创建锚点候选才能被认领；查询不写远端，也不重试创建。已观察到歧义或持久核对中断时保持阻断。临时锚点在正式发布前清除，最终 slug 或链接中不得残留。
- 已知 ID 草稿续发要求准确核对作者、状态、标题、正文和计划。下一次单独点击发布会再次检查基线，沿用同一 ID，不重复创建或已确认的图片上传。
- 尚有待处理操作的记录不能移动关联，已退休路径不能复用旧回执。关联索引保存路径哈希和稳定 ID，不保存可读路径或笔记正文。
- 无法在本地保存改名保护标记时，当次会话会阻断发布，但不能保证新标记跨重启保留。
- journal 保存哈希、ID 和安全 URL，不保存文章正文或凭据。预览标题、容器和 CSS 与发布正文分离。

</details>

## 配对版

### 安装两个插件

配对版要求 Obsidian 桌面版 1.11.4 或更新版本、WordPress 7.1.4 或更新版本及 PHP 8.3 或更新版本。WordPress 站点须启用 HTTPS、REST API 和应用程序密码。

1. 从同一配对版本取得 `notepress.zip` 和 `notepress-wordpress.zip`。在 WordPress 后台的「插件 → 安装插件」上传并启用 `notepress-wordpress.zip`。
2. 将 `notepress.zip` 解压到 `<Vault>/.obsidian/plugins/notepress/`，在 Obsidian 的「设置 → 第三方插件」中启用 NotePress。
3. 在 NotePress 设置中填写 WordPress 的 HTTPS 站点根地址和作者用户名，并选择该账号的[应用程序密码](#wordpress-应用程序密码)。

从 `0.2.0` 升级到配对版时，保留 Vault 内 NotePress 的设置和数据，并先在目标站安装兼容的 WordPress 插件。旧版单向发布记录不会自动创建工作稿关联。通过 **选择文章并检查** 明确选择有效工作稿，再关联原笔记。升级前先核对旧版未确认的发布操作。

### 写作与发布

在 WordPress 后台的「文章 → NotePress 写作」新建草稿，或从自己的文章列表进入该文章的「NotePress 写作」。填写 Markdown 正文后点击 **保存工作稿**，再到 Obsidian 导入。

在 Obsidian 中打开 **选择文章并检查**，首屏会自动加载。选中文章后会自动检查当前工作稿。可以在已有文件夹中点击 **预览新建笔记**，核对后 **确认导入并关联**。也可以从 Vault 选择已有笔记，比较后决定保留本地、采用 WordPress 正文或手动合并。已有笔记保留文件名和 frontmatter，关联保存 WordPress 原标题。确认期间任一端发生变化，需要核对更新后的差异并再次确认。

采用或合并正文时，实际引用且通过核验的 WordPress 图片保存到笔记同目录。无法取回的图片保留原引用并显示提示。重启后可用 **检查当前笔记关联文章** 读取关联、核对原站点和文章以及待交回状态。若笔记已写入而关联未能保存，等文件出现在 Vault 后选择这份笔记重试。关联使用 Vault 相对路径，重启后请在原路径打开笔记。

打开关联笔记，运行 **检查当前笔记关联文章**，面板会自动检查两端改动。单边改动可在比较后确认采用 WordPress 正文或交回本地正文。双端均改动时，面板保留两份正文并暂停交回与发布。交回保留工作稿的标题、摘要、分类和标签。交回结果核实后，同一面板自动加载该修订的 WordPress 预览。两端原本一致时也可主动打开预览。核对标题、正文与文章 ID，再确认发布。结果不确定时，先点击 **核对原操作结果**。

可直接在关联笔记中粘贴 PNG 或 JPEG 截图。检查面板列出本次待上传的文件，点击 **确认上传图片并交回工作稿** 后才会上传。重复引用共用一份 WordPress 附件，笔记继续使用原有本地图片引用。远程图片会显示提示。若上传结果不确定，先核对原操作，再确认继续交回，已核实的附件会直接复用。

已关联的截图稿件可按这个顺序操作。粘贴图片后运行 **检查当前笔记关联文章**，核对文件并确认交回，再打开 **活动主题预览**，核对显示的稿件版本和图片。点击 **刷新站点预览** 可重新读取保存的版本和活动主题。发布需要单独确认。主题或区块不受支持时，界面会说明回退至内置预览的原因。

本地预览依赖 Vault 内的图片文件。若直接复制了 WordPress 工作稿中未转换的 `notepress-media:` 引用，本地预览会提示不支持。正常粘贴和交回保留 Vault 图片引用，导入成功取回的图片也会转换为本地引用。

列表检查分别读取文章状态和工作稿。首次导入建立比较基线，之后才能判断哪一端发生变化。采用 WordPress 正文、交回和发布各有独立的版本检查和确认。当前可导入符合条件的有效 Markdown 工作稿，纯 HTML 文章和历史修订暂不支持导入。

产品方向是在 WordPress 与桌面 Obsidian 各安装一个 NotePress 插件，同一仓库维护，分别生成安装包。目标是通过明确交接工作稿、冲突检测和作者发布维护同一文章 ID；普通作者不需要其他社区插件、自定义主题、CLI/SSH、Composer、Node/Astro、Python、WSL 或额外常驻桥接。

模块与数据边界见[架构](docs/architecture.md)，已实现契约见[协议](docs/protocol.md)。

开发命令、依赖锁定及按改动选择验证的规则统一维护在 [CONTRIBUTING](CONTRIBUTING.md)；WordPress 独立安装包和受保护集成检查见[开发说明](wordpress/README.md)。

## Draft 发布流程

配对发行工作流准备包含 Obsidian 和 WordPress 安装包的 GitHub 草稿，生成校验和并重新下载核对。维护者单独确认后发布。版本、标签与发布检查见 [CONTRIBUTING](CONTRIBUTING.md#commits-and-releases)。

## 模块与验证

- [架构](docs/architecture.md)：双端入口、依赖关系与数据归属。
- [协议](docs/protocol.md)：已实现接口和一致性边界。
- [贡献指南](CONTRIBUTING.md)：开发命令、必要验证及 PR／发布流程。

本地测试、原生界面和真实 WordPress HTTPS 分层报告；安全问题按 [SECURITY](SECURITY.md) 私下报告。

## 许可证

本仓库开发源码采用 GNU 通用公共许可证第 3 版或（由你选择）任何后续版本（`GPL-3.0-or-later`），不提供担保，完整条款见 [LICENSE](LICENSE)。此次添加不改写历史发行资产。第三方组件保留各自的许可证与版权声明，产品许可证不会取代它们。当前直接依赖见 [THIRD_PARTY_NOTICES.md](THIRD_PARTY_NOTICES.md)。
