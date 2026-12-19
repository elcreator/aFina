<?php

namespace Elcreator\aFina\Capabilities;

/**
 * How far a package takes an accounting task. Every level but `unverified` is a claim and needs evidence
 * ({@see CapabilityEvidence}). None of them says that a setup meets the law.
 */
enum CapabilityLevel: string
{
    /** The package does it by itself. */
    case AUTOMATED = 'automated';
    /** The package does a part; a person does the rest (Capability::$manualRoute). */
    case ASSISTED = 'assisted';
    /** Not done by the package: it is done in the connected service or by the accountant. */
    case EXTERNAL_ONLY = 'external_only';
    /** The package does not do it, or not as this connection is set up. */
    case UNSUPPORTED = 'unsupported';
    /** Nobody has shown what happens. Never to be read as supported. */
    case UNVERIFIED = 'unverified';
}
