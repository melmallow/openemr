<?php

declare(strict_types=1);

namespace OpenEMR\Modules\ClinicalCopilot\Observability;

/**
 * LangSmith run types for span classification.
 *
 * @package   OpenEMR
 * @link      https://www.open-emr.org
 * @license   https://github.com/openemr/openemr/blob/master/LICENSE GNU General Public License 3
 */
enum RunType: string
{
    case Chain = 'chain';
    case Tool = 'tool';
    case Llm = 'llm';
}
