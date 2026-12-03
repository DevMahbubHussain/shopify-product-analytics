# Laravel MCP Server: Model Eval Suite Architecture (`laravel/ai`)

> Status: planned. The eval suite is not implemented yet; this document is the design it will follow.

This document details the architecture, design contracts, synthetic benchmark datasets, scoring mechanisms, and deterministic test harnesses for the Model Context Protocol evaluation suite built with the official Laravel AI SDK (`laravel/ai`).

---

## 1. Architectural Role & Execution Boundaries

In accordance with **MCP PRD §5.3, §12.1, and §15.4**:
- **No Model Inference in the Request Path:** The application operates on a **Bring Your Own AI (BYO-AI)** model. Merchant requests hitting `POST /mcp` execute pure, deterministic SQL against precomputed PostgreSQL aggregates (`product_daily_metrics`) via `App\Analytics\Services\*`. There is zero AI inference overhead or token cost during standard merchant operations.
- **Dedicated Evaluation Harness:** The Laravel AI SDK (`laravel/ai`) is utilized strictly outside the customer request path as an automated test harness to measure external model accuracy, detect tool-description regressions, and prevent prompt drift before releases.
- **Strict Synthetic Isolation:** Evals run exclusively against seeded, synthetic test fixture shops. Real merchant data or protected customer information is never transmitted to AI evaluation providers.

```
+─────────────────────────────────────────────────────────────────────────────────────────+
|                           Automated CI / Nightly Eval Runner                            |
|                       (php artisan test --group=mcp-evals)                              |
+─────────────────────────────────────────────────────────────────────────────────────────+
                                           │
                           Dispatches Golden Benchmark Suite
                                           │
                                           ▼
+─────────────────────────────────────────────────────────────────────────────────────────+
|                        McpEvalAgent (powered by laravel/ai)                             |
|                                                                                         |
|  • Configured with a model provider from config/ai.php                                  |
|  • Ingests Server Tools via Client::web($url)->withToken($token)->tools()               |
|  • Prompts model with realistic merchant analytical queries                             |
|  • Captures Structured Output: { tools_called: [...], parameters: {...}, answer: ... }  |
+─────────────────────────────────────────────────────────────────────────────────────────+
                                           │
                           Executes MCP Tool RPC Calls
                                           │
                                           ▼
+─────────────────────────────────────────────────────────────────────────────────────────+
|                             Local MCP Server (POST /mcp)                                |
|                                                                                         |
|  • AnalyticsServer dispatches to GetAnalyticsOverview, FindHighRefundProducts, etc.     |
|  • Queries Synthetic Fixture Store (acme-eval-fixture.myshopify.com)                    |
|  • Returns structured analytical JSON matching outputSchema                             |
+─────────────────────────────────────────────────────────────────────────────────────────+
                                           │
                          Grades Response Against Golden Truth
                                           │
                                           ▼
+─────────────────────────────────────────────────────────────────────────────────────────+
|                                Accuracy Scoring Engine                                  |
|                                                                                         |
|  1. Tool Selection Accuracy: Did the model call the expected tool? (Threshold: >= 90%)   |
|  2. Argument Validity: Were date boundaries, limits, and identifiers correctly formatted?|
|  3. Numeric Parity: Do the reported net sales, units, and refunds match fixture totals? |
+─────────────────────────────────────────────────────────────────────────────────────────+
```

---

## 2. Evaluation Agent Design (`McpEvalAgent`)

The evaluation agent is defined under `backend/app/Ai/Agents/McpEvalAgent.php` using `laravel/ai`:

```php
namespace App\Ai\Agents;

use Laravel\Ai\Agent;
use Laravel\Ai\Contracts\HasStructuredOutput;

final class McpEvalAgent extends Agent implements HasStructuredOutput
{
    public function instructions(): string
    {
        return <<<'INSTRUCTIONS'
You are a commerce analytics assistant.
Answer the user's questions about store performance strictly using the available tools.
Do not guess numbers or calculate metrics yourself; always invoke the relevant analytical tool.
Return your evaluation in structured JSON format with the tools called, arguments used, and final answer.
INSTRUCTIONS;
    }

    public function schema(): array
    {
        return [
            'type' => 'object',
            'required' => ['tool_called', 'arguments', 'derived_metrics'],
            'properties' => [
                'tool_called' => ['type' => 'string'],
                'arguments' => ['type' => 'object'],
                'derived_metrics' => [
                    'type' => 'object',
                    'properties' => [
                        'net_sales' => ['type' => 'number'],
                        'orders' => ['type' => 'integer'],
                        'units_sold' => ['type' => 'integer'],
                    ],
                ],
                'reasoning' => ['type' => 'string'],
            ],
        ];
    }
}
```

---

## 3. The Golden Benchmark Dataset

The evaluation suite tests 20+ reference merchant scenarios designed to stress-test intent recognition, argument formatting, and metric interpretation:

| Category | Benchmark Prompt | Expected Tool | Key Assertions |
|---|---|---|---|
| **Overview & KPIs** | *"How did our store perform in the last 30 days compared to the prior period?"* | `get_analytics_overview` | Model calculates exact store-local dates, requests comparison, and correctly extracts `current.net_sales`. |
| **Trend Analysis** | *"Show me our weekly sales trend for November 2026."* | `get_sales_trend` | Model passes `interval: "week"`, formats valid start/end dates, and respects boundary parameters. |
| **Product Ranking** | *"What are our top 10 bestselling products by units sold?"* | `list_product_performance` | Model specifies `sort_by: "units_sold"`, `sort_direction: "desc"`, and `limit: 10`. |
| **Refund Detection** | *"Which high-selling items have a return rate higher than 15%?"* | `find_high_refund_products` | Model selects `find_high_refund_products` instead of generic listing, passing `min_refund_rate: 15.0`. |
| **Product Detail** | *"Give me a deep dive on our Lunar Backpack including variant breakdowns."* | `get_product_analytics` | Model resolves handle/ID, specifies `include_variants: true`, and verifies variant rows. |
| **Data Freshness** | *"Has our store finished syncing historical orders yet?"* | `get_sync_status` | Model selects sync status tool and evaluates `status` and `orders_completed`. |

---

## 4. Scoring Metrics & Success Gates

Per **MCP PRD §3.2 and §15.4**, releases must satisfy three primary quality gates:

### 4.1. Tool Selection Accuracy ($\ge 90\%$)
Measures whether the external model correctly resolves natural-language intent to the optimal MCP tool schema:
$$\text{Accuracy} = \frac{\sum \text{Correct Tool Invocations}}{\text{Total Benchmark Prompts}} \ge 0.90$$

### 4.2. Argument Validity ($100\%$)
Zero validation failures on tool arguments:
- Dates must conform strictly to `YYYY-MM-DD`.
- Date intervals must be chronologically ascending ($from \le to$) and within store history limits.
- Limits must not exceed 50.
- Percentages must lie between 0.0 and 100.0.

### 4.3. Cent-for-Cent Numeric Parity ($100\%$)
Values quoted in the agent's structured response must exactly match precomputed totals in `product_daily_metrics` without rounding errors, floating-point drift, or currency conflation.

---

## 5. Dual-Mode Test Execution (Fast CI vs Live Nightly)

To balance immediate CI feedback with thorough multi-model evaluation:

### 5.1. Deterministic Fast CI (`vendor/bin/pest`)
- **Execution:** Runs automatically with every test pass.
- **Mechanism:** Uses `McpEvalAgent::fake()` and `Agent::preventStrayPrompts()`.
- **Runtime:** Sub-second (0 network latency, 0 token expenditure).
- **Purpose:** Verifies that prompt templates, structured output JSON schemas, tool binding methods, and scoring assertions function correctly without contacting external APIs.

### 5.2. Live Multi-Provider Nightly (`php artisan mcp:eval`)
- **Execution:** Excluded from the default test runner; executed on a nightly cron or prior to major releases.
- **Providers:** every provider configured in `config/ai.php`, each with a larger and a smaller model, so tool-selection accuracy is compared across providers and model sizes.
- **Reporting:** Outputs structured performance metrics to console and logs accuracy regressions.

---

## 6. Multi-Platform Neutrality & Safety

- **No Platform Leakage:** Eval prompts and tool descriptions adhere strictly to platform-neutral terminology (Constraint **C1**).
- **No Training Guarantee:** Synthetic stores ensure compliance with Shopify API Terms section 2.3(24) and 6.2(8). Under no circumstances are live merchant transactions utilized for model evaluations.
