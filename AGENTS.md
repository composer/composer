# Instructions for AI agents

## Development

- Run tests via `vendor/bin/simple-phpunit`, not `vendor/bin/phpunit`, and use `--filter` with the class name rather than the file path to run a single test suite.
- When adding CLI flags or environment variables, document them in `doc/03-cli.md`.

## Security

Read [doc/articles/security.md](doc/articles/security.md) before working on anything security related, whether you are fixing, reviewing, or looking for an issue.

- It defines what Composer trusts and what it protects against. An issue is only a vulnerability if it crosses one of the boundaries described there.
- Running Composer with plugins or scripts enabled on untrusted files is expected to allow code execution. Findings involving files in the project directory must be reproducible with `--no-plugins --no-scripts` to qualify.
- Findings outside of these boundaries can still be fixed as hardening through a regular pull request, but they are not to be reported or described as vulnerabilities.
- Vulnerabilities are reported privately as described in that document, never in public issues or pull requests.
