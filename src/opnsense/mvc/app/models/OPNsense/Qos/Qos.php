<?php

/*
 * Copyright (c) 2026 os-qos-manager contributors
 * SPDX-License-Identifier: BSD-2-Clause
 */

namespace OPNsense\Qos;

use OPNsense\Base\BaseModel;
use OPNsense\Base\Messages\Message;

/**
 * QoS Manager settings model (mounted at //OPNsense/Qos).
 */
class Qos extends BaseModel
{
    /** Traffic categories the priority page knows about (key => label). */
    public const CATEGORIES = [
        'dns_ack' => 'DNS & TCP ACK',
        'gaming' => 'Gaming',
        'voip' => 'VoIP & calls',
        'streaming' => 'Video streaming',
        'browsing' => 'Interactive browsing',
        'video_calls' => 'Video conferencing',
        'social' => 'Social & messaging',
        'downloads' => 'Downloads & updates',
        'cloud_backup' => 'Cloud backup & sync',
        'bulk_p2p' => 'P2P & bulk traffic',
    ];

    /** Categories that have a provider (domain) list. */
    public const PROVIDER_CATEGORIES = [
        'streaming', 'gaming', 'voip', 'browsing', 'social', 'downloads', 'cloud_backup', 'video_calls',
    ];

    public function performValidation($validateFullModel = false)
    {
        $messages = parent::performValidation($validateFullModel);

        $pattern = (string)$this->general->policy_view_pattern;
        if (($validateFullModel || $this->general->policy_view_pattern->isFieldChanged()) && !self::isValidPattern($pattern)) {
            $messages->appendMessage(new Message(
                gettext('This is not a valid regular expression.'),
                $this->general->policy_view_pattern->__reference
            ));
        }

        $lineNames = [];
        foreach ($this->lines->line->iterateItems() as $line) {
            $lineNames[] = (string)$line->name;
            foreach ([['min_down', 'max_down'], ['min_up', 'max_up']] as [$min, $max]) {
                if ((int)(string)$line->$min > (int)(string)$line->$max) {
                    $messages->appendMessage(new Message(
                        gettext('The minimum must not be larger than the maximum.'),
                        $line->$min->__reference
                    ));
                }
            }
            if ((string)$line->adaptive === '1' && ((string)$line->pipe_down === '' || (string)$line->pipe_up === '')) {
                $messages->appendMessage(new Message(
                    gettext('Adaptive shaping needs both a download and an upload pipe.'),
                    $line->adaptive->__reference
                ));
            }
        }

        foreach (['line', 'target_line'] as $field) {
            $value = (string)$this->overflow->$field;
            if ($value !== '' && !in_array($value, $lineNames, true)) {
                $messages->appendMessage(new Message(
                    gettext('No line with this name is configured.'),
                    $this->overflow->$field->__reference
                ));
            }
        }
        if ((string)$this->overflow->enabled === '1') {
            foreach (['line', 'target_gateway'] as $field) {
                if ((string)$this->overflow->$field === '') {
                    $messages->appendMessage(new Message(
                        gettext('Required when overflow is enabled.'),
                        $this->overflow->$field->__reference
                    ));
                }
            }
        }
        if ((int)(string)$this->overflow->low_pct >= (int)(string)$this->overflow->high_pct) {
            $messages->appendMessage(new Message(
                gettext('The release level must be lower than the saturation level.'),
                $this->overflow->low_pct->__reference
            ));
        }

        return $messages;
    }

    /**
     * Wrap a user supplied pattern into a safe PCRE expression.
     */
    public static function patternToRegex(string $pattern): string
    {
        return '/' . str_replace('/', '\/', $pattern) . '/i';
    }

    public static function isValidPattern(string $pattern): bool
    {
        if ($pattern === '' || strlen($pattern) > 200) {
            return false;
        }
        return @preg_match(self::patternToRegex($pattern), '') !== false;
    }
}
