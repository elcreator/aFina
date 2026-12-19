<?php

namespace Elcreator\aFina\Capabilities;

/** Why an answer is not simply what the package declared. */
enum CapabilityReason: string
{
    /** The package registered no declaration. */
    case NOT_DECLARED = 'not_declared';
    /** The package's declaration was refused; see CapabilityRegistry::error(). */
    case DECLARATION_INVALID = 'declaration_invalid';
    /** The declaration does not name the area. */
    case AREA_UNTESTED = 'area_untested';
    case TRANSACTION_UNTESTED = 'transaction_untested';
    /** Declared for other jurisdictions. A line that is not country-specific is shown with it, for its needs and route. */
    case JURISDICTION_UNTESTED = 'jurisdiction_untested';
    /** Declared for another kind of legal entity, or the seller's is not known. */
    case ENTITY_UNTESTED = 'entity_untested';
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
