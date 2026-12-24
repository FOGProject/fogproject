<?php
/**
 * Stands in for the certificate check, so a router test can bind an agent.
 *
 * The real Principal::verify() needs a certificate that chains to the agent CA
 * bundle inside the web tree, and a test must not write there. This one says
 * every request carries a verified certificate. The host lookup behind it is
 * still the router's own, against the test's database.
 * tests/agent-principal.test.php covers the real class.
 *
 * Require this file before anything loads FOG\Agent\Principal.
 *
 * Not a test: tests/run-all.sh runs only tests/*.test.*.
 */

/**
 * Aliased, not declared, as FOG\Agent\Principal: phpstan reads tests/ as one
 * program, and a second declaration would hide the real class from every
 * other test.
 */
class AgentPrincipalShim
{
    const AUTH_SOURCE = 'agent';

    /**
     * @param array  $server The server table.
     * @param string $bundle The CA bundle path.
     *
     * @return array
     */
    public static function verify(array $server, $bundle)
    {
        return ['fingerprint' => str_repeat('a', 64), 'not_after' => 0];
    }
}

class_alias(AgentPrincipalShim::class, 'FOG\\Agent\\Principal');
