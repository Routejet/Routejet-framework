# RouteJet documentation

- [Middleware: create, register, and test your own](middleware.md)
- [Configuration: the single project config.php](../README.md#configuration)
- [Security behavior and deployment notes](security.md)
- [Models: SQLite, MySQL, safe queries, and transactions](models.md)
- [Authentication: JWT login, refresh tokens, and protected routes](auth.md)
- [Migrations: portable schemas, CLI commands, and rollback](migrations.md)
- [Project setup, routing, deployment, and benchmarks](../README.md)

## Write your own documentation

Add a Markdown file under `docs/`, such as `docs/request-validation.md`. Use this outline:

```markdown
# Feature name

Explain what the feature does and when to use it.

## Quick start

Show the smallest working example, including imports and its file location.

## Configuration

Explain required settings, defaults, and execution order.

## Errors and edge cases

Describe rejected inputs and resulting responses.

## Testing

Show how to verify the example and expected results.
```

Link the new guide from this index. Use relative links between repository documents, fenced code blocks with language names, and examples that match the public API. Explain route-cache rebuilds or FPM reloads when a change requires them. Run the examples and relevant tests before publishing documentation changes.
