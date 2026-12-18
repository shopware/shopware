# MCP tool error codes

A failed tool call carries a stable `code`, a message for the model and the user, and where it applies a pointer to the field and the index of the record.
Clients match on the `code`; the message can change.

## Where a client reads the error

A client on protocol revision 2025-06-18 or later gets `isError: true` and the error in `structuredContent.error`:

```json
{
  "error": {
    "code": "required_field_missing",
    "message": "record 1, /name: This value should not be blank.",
    "pointer": "/name",
    "recordIndex": 1
  }
}
```

`pointer` and `recordIndex` are left out when the failure is not tied to a field or a record.
`details` is left out when empty.
Older clients get the legacy envelope `{"success": false, "error": "…", "code": "…"}`, with the same `pointer` and `recordIndex` keys when they are set.

## Pointer and record index

`recordIndex` is the position of the record in the payload of the write, starting at 0.
A write of one object is a batch of one, so its record index is 0.
`pointer` is a JSON pointer into that record, for example `/price/0/gross` or `/translations/<languageId>/name`.

The DAL reports field violations with the index of the record.
A failure that the database reports, a missing value, a missing reference or a duplicate value, names neither the record nor the path to the failing row, so it has no `pointer` and no `recordIndex`.
The failing row can be a nested record, for example a custom field written with its set, so the name of its field would point at the wrong field of the written record.
The message names the field instead: a missing reference with its entity, and a duplicate value with its entity when its unique key is named `uniq.<table>.<column>` and the DAL knows the column.

A validator that runs after the write, such as the one of languages, names the record by its id instead of its index, for example `/<languageId>/translationCodeId`.
That is no pointer into the payload, so such a failure has no `pointer` and no `recordIndex`, and its message names the record.

A Store API route validates its request instead of a batch of records.
Its violations get a `pointer` into the request data, for example `/email`, and no `recordIndex`.

## Codes

| Code | Meaning | `pointer` | `recordIndex` |
|---|---|---|---|
| `tool_error` | Generic failure of a tool, with its message. For a Shopware exception with a client status code, `details.errorCode` holds its error code. | no | no |
| `invalid_arguments` | The arguments of the call are wrong: malformed JSON, an unknown entity or an invalid criteria. | no | no |
| `not_found` | A record, such as an order to read or the rows to delete, does not exist. | no | no |
| `missing_privilege` | The user lacks a privilege; the message lists it, and `details.privileges` when the privileges are known. Also the write of an entity that is protected in the scope of the call, such as `notification`. | no | no |
| `validation_failed` | A value violates a constraint of the field, for example a wrong type, or the DAL or a Store API route rejects the field. | yes | yes |
| `required_field_missing` | A required field is missing or blank. | when the DAL reports it | when the DAL reports it |
| `reference_not_found` | A field references a record that does not exist. | no | no |
| `duplicate_value` | A value that has to be unique exists already. A duplicate the DAL reports with an exception of its domain, such as a taken product number, currency ISO code or technical name, keeps its message and has its error code in `details.errorCode`. | no | no |
| `delete_restricted` | The record cannot be deleted because other records use it; `details.usages` lists them when the DAL knows them. | no | no |
| `write_failed` | A write failed for several reasons at once, or for a database constraint of no known kind. | no | no |
| `app_error` | An app tool call failed: the app answered with an error status or an empty response. The message names the HTTP status, and the error body of the app stays in the server log. A failure envelope the app answers with itself keeps its own message and code. | no | no |
| `internal_error` | An unexpected exception. The message names no cause; the exception is in the server log. | no | no |

## Several failures in one write

A write that fails for several fields or records returns one error with the code `write_failed`.
Every failure is listed under `details.violations`, each with its own `code`, `message`, `pointer` and `recordIndex`, and its `details` when it has some, for example the `usages` of a restricted delete:

```json
{
  "error": {
    "code": "write_failed",
    "message": "2 errors while writing: 1. record 0, /name: This value should not be blank. 2. record 1, /taxRate: This value should be of type numeric.",
    "details": {
      "violations": [
        {"code": "required_field_missing", "message": "record 0, /name: This value should not be blank.", "pointer": "/name", "recordIndex": 0},
        {"code": "validation_failed", "message": "record 1, /taxRate: This value should be of type numeric.", "pointer": "/taxRate", "recordIndex": 1}
      ]
    }
  }
}
```

At most 50 violations are listed; `details.totalViolations` holds the count when there are more.
A single failure is the error itself, without `details.violations`.

## What never reaches the client

The message of a database exception names tables, columns and values, so it is never sent.
The mapper describes a database constraint by its kind, and an exception it knows nothing about becomes `internal_error`.
The exception, with its message and trace, goes to the `mcp` log channel, together with the name of the tool and, for a missing reference, the database messages of its violations.
A tool that wants its own message sends it with a `ToolCallException` or returns `errorResult()`.

## Dry run

A dry run fails with the same error as the write, because the operation is rolled back and the exception is rethrown to the same handler.
A failed rollback is reported as `internal_error` with the message "Dry-run rollback failed: data may have been persisted."
The rollback exception goes to the `mcp` log, and so does the exception of the operation when it failed too, as it is often the cause.

## Reporting an error

The code, the pointer and the tool name are enough to describe a failure without free text.
A bug report or an agent can quote them as they are.
