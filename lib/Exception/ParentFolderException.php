<?php

declare(strict_types=1);

// SPDX-FileCopyrightText: Martin <dev@amsys.cz>
// SPDX-License-Identifier: AGPL-3.0-or-later

namespace OCA\SetTarget\Exception;

/**
 * The parent folder of a target is not usable in the account of the
 * recipient. This is an expected refusal, not a server fault.
 */
class ParentFolderException extends \RuntimeException {
}
