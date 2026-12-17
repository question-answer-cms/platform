<!-- Generated from docs/api/openapi-v1.json by OpenApiDocsGenerator. Do not edit by hand. -->

# QuestionAnswer CMS REST API (v1.0.0)

## Operations

| Method | Path | Operation ID | Summary | Responses |
| --- | --- | --- | --- | --- |
| `GET` | `/api/v1/answers/{id}` | `getAnswer` | Get an answer by stable ID | `200`, `404` |
| `GET` | `/api/v1/questions` | `listQuestions` | List published questions | `200`, `400` |
| `POST` | `/api/v1/questions` | `createQuestion` | Create a question | `201`, `400` |
| `GET` | `/api/v1/questions/{id}` | `getQuestion` | Get a question by stable ID | `200`, `404` |
| `PATCH` | `/api/v1/questions/{id}` | `updateQuestion` | Update a question by stable ID | `200`, `400`, `404` |
| `GET` | `/api/v1/questions/{id}/answers` | `listAnswers` | List answers for a question | `200` |
| `POST` | `/api/v1/questions/{id}/answers` | `createAnswer` | Create an answer on a question | `201`, `400` |
| `GET` | `/api/v1/questions/{id}/clarifications` | `listClarifications` | List clarifications for a question | `200` |
| `POST` | `/api/v1/questions/{id}/clarifications` | `createClarification` | Create a clarification on a question | `201`, `400` |
| `GET` | `/api/v1/search` | `searchContent` | Search questions and answers | `200` |
| `GET` | `/api/v1/topics` | `listTopics` | List topics | `200` |
| `GET` | `/api/v1/topics/{slug}` | `getTopic` | Get a topic by slug | `200`, `404` |

## Operation Details

### `GET /api/v1/answers/{id}` (`getAnswer`)

Get an answer by stable ID

**Parameters:**
- `id` (path, required)

### `GET /api/v1/questions` (`listQuestions`)

List published questions

**Parameters:**
- `` (, optional)
- `` (, optional)
- `locale` (query, optional)
- `topic` (query, optional)
- `status` (query, optional)
- `answered` (query, optional)
- `since` (query, optional)

### `POST /api/v1/questions` (`createQuestion`)

Create a question

### `GET /api/v1/questions/{id}` (`getQuestion`)

Get a question by stable ID

**Parameters:**
- `id` (path, required)

### `PATCH /api/v1/questions/{id}` (`updateQuestion`)

Update a question by stable ID

**Parameters:**
- `id` (path, required)

### `GET /api/v1/questions/{id}/answers` (`listAnswers`)

List answers for a question

**Parameters:**
- `id` (path, required)

### `POST /api/v1/questions/{id}/answers` (`createAnswer`)

Create an answer on a question

**Parameters:**
- `id` (path, required)

### `GET /api/v1/questions/{id}/clarifications` (`listClarifications`)

List clarifications for a question

**Parameters:**
- `id` (path, required)

### `POST /api/v1/questions/{id}/clarifications` (`createClarification`)

Create a clarification on a question

**Parameters:**
- `id` (path, required)

### `GET /api/v1/search` (`searchContent`)

Search questions and answers

**Parameters:**
- `q` (query, optional)
- `locale` (query, optional)

### `GET /api/v1/topics` (`listTopics`)

List topics

### `GET /api/v1/topics/{slug}` (`getTopic`)

Get a topic by slug

**Parameters:**
- `slug` (path, required)

## Schemas

### `Answer`

- `body`: `string` (required)
- `id`: `string` (required)
- `question_id`: `string` (required)

### `BodyInput`

- `body`: `string` (required)
- `locale`: `string` (required)

### `Clarification`

- `body`: `string` (required)
- `id`: `string` (required)
- `question_id`: `string` (required)

### `PaginationMeta`

- `has_more`: `boolean` (required)
- `limit`: `integer` (required)
- `next_cursor`: `mixed` (required)

### `ProblemDetails`

- `detail`: `string` (required)
- `status`: `integer` (required)
- `title`: `string` (required)
- `type`: `string` (required)

### `Question`

- `body`: `string` (optional)
- `id`: `string` (required)
- `locale`: `string` (required)
- `slug`: `string` (required)
- `title`: `string` (required)

### `QuestionInput`

- `body`: `string` (required)
- `locale`: `string` (required)
- `title`: `string` (required)

### `SearchResult`

- `id`: `string` (required)
- `locale`: `string` (required)
- `title`: `string` (required)
- `type`: `string` (required)

### `Topic`

- `id`: `string` (required)
- `name`: `string` (required)
- `slug`: `string` (required)

