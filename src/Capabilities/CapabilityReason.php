<?php

namespace Elcreator\aFina\Capabilities;

/** Why an answer is not simply what the package declared. */
enum CapabilityReason: string
{
    /** The package registered no declaration. */
    case NOT_DECLARED = 'not_declared';
    /** The package's declaration was refused; see CapabilityRegistry::error(). */
    case DECLARATION_INVALID = 'declaration_invalid';
    /** The declaration does not name the entity. */
    case ENTITY_UNTESTED = 'entity_untested';
    case TRANSACTION_UNTESTED = 'transaction_untested';
    case JURISDICTION_UNTESTED = 'jurisdiction_untested';
    /** Declared for another API edition, or the connection's edition is not known. */
    case EDITION_UNTESTED = 'edition_untested';
    /** Declared, but for other dates. */
    case NOT_EFFECTIVE = 'not_effective';
    case CONNECTION_INACTIVE = 'connection_inactive';
    case SETTING_OFF = 'setting_off';
    case PERMISSION_MISSING = 'permission_missing';
    /** A setting or permission it depends on could not be read. */
    case LIVE_STATE_UNKNOWN = 'live_state_unknown';
}
