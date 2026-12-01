# 排球临场记录服务（FIVB 2025–2028 规则引擎）

记录台实时上报**发球、得分、换人、自由人替换**，服务逐条校验合规性、维护两队
场上轮次，并在判罚轮次错误时定位出错时刻、回滚该队此后的得分。规则依据国际排联
《Official Volleyball Rules 2025–2028》现行正式版本，条文与代码的逐条对照见
[`RULES_MAPPING.md`](RULES_MAPPING.md)。

## 为什么这样设计

规则 7.7.2 要求记录员在轮次错误被发现时"确定出错的确切时刻"，并取消该队从那一刻
起的全部得分、保留对方得分。要可靠地做到这一点，引擎没有采用可变记分表，而是：

- **只追加事件日志**：每个动作都是带序号的不可变事件，任何状态都能由日志重放；
- **状态快照 + 重放**：局开始和每次判罚后存档，晚发现的错误通过回滚到出错时刻处理；
- **规则与传输分离**：`Volley\Engine` 不依赖 HTTP，API 层只是薄薄的适配器。

## 目录结构

```
src/
  Model/        枚举与值对象：队伍、位置、名单、上场表、事件信封
  Engine/       规则引擎（MatchEngine 为入口）、状态对象、时钟抽象
  Rules/        RulesViolation：稳定错误码 + 援引规则号
  Api/          HTTP 适配层、仓储接口与 JSON 文件实现
public/         PHP 内置服务器前端控制器
tests/          35 个 PHPUnit 测试（规则单元 + API 集成 + 事件重放）
bin/smoke.sh    真实 HTTP 端到端冒烟脚本
reference/      官方规则 PDF 与提取文本（调研素材，非运行依赖）
```

## 快速开始

```bash
composer install
php -S 127.0.0.1:8080 -t public public/index.php
# 另开一个终端：
./bin/smoke.sh
```

## API 一览

所有请求/响应均为 JSON。规则违例返回 `422`，响应体带稳定错误码 `error` 和
援引条文 `rule_ref`，例如：

```json
{ "error": "LIBERO_REPLACEMENT_RALLY_GAP",
  "message": "A completed rally must separate two Libero replacements (Rule 19.3.2.1)",
  "rule_ref": "19.3.2.1" }
```

| 方法 | 路径 | 说明 |
| --- | --- | --- |
| POST | `/matches` | 创建比赛，提交两队 12 人名单与自由人号码 |
| POST | `/matches/{id}/lineups` | 提交某队本局首发阵容（位置 1–6 → 球衣号） |
| POST | `/matches/{id}/sets/start` | 开赛/开新局，指定首发球队 |
| POST | `/matches/{id}/service-hits` | 上报一次发球；返回是否符合轮转顺序及应发球队员 |
| POST | `/matches/{id}/points` | 上报回合胜方，引擎处理得分与侧向后轮转 |
| POST | `/matches/{id}/substitutions` | 常规换人（单对或 `pairs` 多对、`exceptional` 例外换人） |
| POST | `/matches/{id}/libero-replacements` | 自由人替换（入场/离场/双自由人切换） |
| POST | `/matches/{id}/rotation-faults` | 判罚轮次错误：定位、取消得分、纠正阵容、判给对方 1 分 |
| GET  | `/matches/{id}` | 当前完整状态快照（比分、场上阵容、换人次数、自由人状态） |
| GET  | `/matches/{id}/events` | 完整事件日志（审计用） |

### 轮次错误的处理语义

发球上报时若队员与轮转顺序不符，引擎**不会拒绝记录**——裁判可能在回合结束后才
发现错误（规则 7.7.1.1）。该次发球以 `valid:false` 入日志，回合照常记录；确认判罚
时调用 `/rotation-faults`，引擎返回：

- `fault_event_seq` / `fault_rally_index`：出错的确切事件与回合；
- `points_cancelled` / `cancelled_point_event_seqs`：被取消的得分；
- `undone_event_seqs`：出错窗口内被撤销的换人、自由人替换；
- `score_after` / `court_after`：纠正后的比分与阵容；
- `next_serving_team`：获得下一次发球权的队（对方）。

## 运行测试

```bash
vendor/bin/phpunit
```

覆盖范围包括：侧向后顺时针轮转、错误发球员标记、即时与延迟发现的轮次错误、
6 次换人上限、首发/替补"一对一换回"限制、例外换人、自由人后排限制与回合间隔、
自由人轮转至前排的强制替换、事件日志重放一致性、完整 HTTP 链路。

## 已知范围边界

以下规则有意未纳入本版本，可在引擎上直接扩展：

- 暂停（15.4）、延误判罚（16）、不良行为与制裁（21）；
- 自由人重新指定（19.4）、局间交换场地与决胜局 8 分换边（18.2，仅状态提示）；
- 位置错误（7.5，足部相对位置）——本服务维护逻辑位置轮转，不采集场上足部坐标；
- 挑战（视频回放）流程。
