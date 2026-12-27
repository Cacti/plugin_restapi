# Batches

Several objects of one collection can be read or changed in one request ([AIP-231](https://google.aip.dev/231) to [AIP-235](https://google.aip.dev/235)).

| Method | Limit | What it does |
|---|---|---|
| `GET /devices:batchGet?ids=3,1,2` | 100 ids | Returns the objects in the order of `ids`. Every collection with an id has it. |
| `GET /graphs:batchExport?ids=6,7&timespan=Last Day` | 20 ids | The JSON of `:export` for each graph, over one time window. |
| `POST /devices:batchCreate` | 50 items | `{"requests": [{"device": {...}}]}` |
| `POST /devices:batchUpdate` | 50 items | `{"requests": [{"device": {"name": "devices/12", "notes": "x"}, "updateMask": "notes"}]}` |
| `POST /devices:batchDelete` | 50 items | `{"requests": [{"name": "devices/12", "force": true}]}` |

* **Changes are not all-or-nothing.** Cacti cannot undo its own save functions together, so each item succeeds or fails on its own, in order. The answer is 200 whenever the batch ran. It has `results`, one per item with its own `status` and either the object or an `error`, and `successCount` and `failureCount`.
* **Reads are.** `:batchGet` and `:batchExport` fail when one of the objects does not exist or you cannot see it. A graph whose data cannot be read only fails its own result in `:batchExport`.
* **One retry key covers the batch** (`Idempotency-Key`, or `requestId` in the body). A retry returns the first answer, failed items included, so send those again with a new key.
* **Guard an object with `etag` in its item.** `If-Match` is refused, because it names one object.
* **A batch costs as much as its items would one by one**: 5 for each change and each export, 1 for each object read. One that costs more than your rate limit's burst is refused with the largest size you can send. With the default burst of 120 that is 24 changes.
* **Name each object once.** A batch that names an object twice is refused before anything is changed. Combine its changes in one item.
* **Creating devices from a template can take seconds for each device.** Use small batches and a retry key, so that a request your client or proxy gave up on can be repeated without creating them twice.
* **Not available for** creating API keys, whose secret is shown only once, or for operations.
