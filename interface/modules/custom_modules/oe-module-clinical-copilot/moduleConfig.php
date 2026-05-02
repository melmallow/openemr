<?php

/**
 * Clinical Co-Pilot module configuration.
 *
 * @package OpenEMR
 * @link https://www.open-emr.org
 * @author Melissa Hargis
 * @copyright Copyright (c) 2026 OpenEMR
 * @license https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */

return [
    'name' => 'Clinical Co-Pilot',
    'description' => 'AI-assisted clinical context retrieval with verification.',
    'version' => '0.1.0',
    'author' => 'OpenEMR Community',
    'email' => 'support@open-emr.org',
    'license' => 'GPL-3.0',
    'require' => [
        'openemr' => '>=7.0.0',
    ],
    'tables' => [
        'copilot_conversations',
        'copilot_messages',
        'copilot_audit_log',
    ],
    'globals' => [
        [
            'name' => 'copilot_enabled',
            'type' => 'bool',
            'default' => '1',
            'description' => 'Enable Clinical Co-Pilot',
        ],
        [
            'name' => 'copilot_max_tool_iterations',
            'type' => 'text',
            'default' => '5',
            'description' => 'Maximum LLM tool loop iterations',
        ],
        [
            'name' => 'copilot_response_timeout_ms',
            'type' => 'text',
            'default' => '15000',
            'description' => 'Copilot response timeout in milliseconds',
        ],
        [
            'name' => 'copilot_llm_enabled',
            'type' => 'bool',
            'default' => '0',
            'description' => 'Enable Anthropic Claude for copilot (requires API key via environment)',
        ],
        [
            'name' => 'copilot_anthropic_model',
            'type' => 'text',
            'default' => 'claude-sonnet-4-20250514',
            'description' => 'Anthropic model id for copilot',
        ],
        [
            'name' => 'copilot_langsmith_api_key',
            'type' => 'text',
            'default' => '',
            'description' => 'Optional LangSmith API key (or set COPILOT_LANGSMITH_API_KEY in environment)',
        ],
        [
            'name' => 'copilot_redis_url',
            'type' => 'text',
            'default' => '',
            'description' => 'Optional redis:// URL for copilot response cache (requires php-redis)',
        ],
    ],
    'install' => [
        'sql' => 'sql/install.sql',
    ],
    'upgrade' => [
        '0.1.1' => [
            'sql' => 'sql/upgrade.sql',
        ],
    ],
];
