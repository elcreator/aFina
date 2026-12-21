<?php

namespace Elcreator\aFina\Setup;

/** Who can settle a finding. */
enum SetupRole: string
{
    /** A manager with afina_manage. */
    case MANAGER = 'manager';
    case ACCOUNTANT = 'accountant';
    case TAX_ADVISER = 'tax_adviser';
    /** The connected service: its account owner or its support. */
    case SERVICE = 'service';
    /** Whoever runs the site's server, configuration files and packages. */
    case DEVELOPER = 'developer';
}
