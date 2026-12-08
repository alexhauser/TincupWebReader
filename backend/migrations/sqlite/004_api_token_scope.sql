-- API token scope: 'full' = whole API, 'mcp' = only the read-only MCP connector endpoint /api/mcp.
ALTER TABLE api_tokens ADD COLUMN scope TEXT NOT NULL DEFAULT 'full';
