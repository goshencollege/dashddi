"""Certbot DNS authenticator plugin for DashDDI (host-scoped token)."""
import logging
import time
from typing import Any, Callable

import dns.exception
import requests
from certbot import achallenges, errors
from certbot.display import util as display_util
from certbot.plugins import dns_common
from acme import challenges

from . import propagation

logger = logging.getLogger(__name__)


class Authenticator(dns_common.DNSAuthenticator):
    """DNS Authenticator for DashDDI using a host-scoped token."""

    description = (
        "Obtain certificates using a DNS TXT record via the DashDDI "
        "host self-service API. Requires a host-scoped token generated "
        "from the host detail page in DashDDI."
    )

    def __init__(self, config: Any, name: str) -> None:
        super().__init__(config, name)

    @classmethod
    def add_parser_arguments(
        cls, add: Callable[..., None], default_propagation_seconds: int = 30
    ) -> None:
        super().add_parser_arguments(add, default_propagation_seconds)
        add("credentials", help="Path to the DashDDI credentials INI file.")
        add(
            "max-wait",
            default=300,
            type=int,
            help=(
                "Check the zone's authoritative nameservers until they all serve the "
                "challenge records, for up to this many seconds, instead of sleeping "
                "for --dns-dashddi-propagation-seconds. 0 turns checking off. If the "
                "nameservers can't be checked, the plugin falls back to the sleep."
            ),
        )

    def perform(
        self, achalls: "list[achallenges.AnnotatedChallenge]"
    ) -> "list[challenges.ChallengeResponse]":
        """Create the records, then wait until they're live instead of a fixed sleep."""
        max_wait = self.conf("max-wait")
        if not max_wait:
            return super().perform(achalls)

        self._setup_credentials()
        self._attempt_cleanup = True
        responses = []
        wanted = []
        for achall in achalls:
            domain = achall.identifier.value
            validation_name = achall.validation_domain_name(domain)
            validation = achall.validation(achall.account_key)
            self._perform(domain, validation_name, validation)
            responses.append(achall.response(achall.account_key))
            wanted.append(propagation.Challenge(validation_name, validation))

        display_util.notify(
            f"Waiting up to {max_wait} seconds for the nameservers to serve the challenge records"
        )
        started = time.monotonic()
        try:
            if propagation.wait_for_records(
                wanted,
                max_wait,
                resolvers=self._list_setting("resolvers") or propagation.DEFAULT_RESOLVERS,
                nameservers=self._list_setting("nameservers"),
            ):
                logger.info("Challenge records live after %ds", time.monotonic() - started)
        except dns.exception.DNSException as e:
            seconds = self.conf("propagation-seconds")
            display_util.notify(
                f"Couldn't check the nameservers ({e}); waiting {seconds} seconds instead"
            )
            time.sleep(seconds)
        return responses

    def _list_setting(self, key: str) -> "list[str]":
        """A comma/space-separated list from the credentials file, e.g. dns_dashddi_nameservers."""
        raw = self.credentials.conf(key) or ""
        return [v for v in raw.replace(",", " ").split() if v]

    def more_info(self) -> str:
        return (
            "This plugin uses the DashDDI host self-service API (/api/self) "
            "to create and remove ACME DNS-01 challenge TXT records. "
            "The host-scoped token must be generated on the host being certified."
        )

    def _setup_credentials(self) -> None:
        self.credentials = self._configure_credentials(
            "credentials",
            "DashDDI credentials INI file",
            {
                "url": "Base URL of the DashDDI instance (e.g. https://dashddi.example.com)",
                "token": "Host-scoped API token (generated from the host detail page in DashDDI)",
            },
        )

    def _ssl_verify(self) -> "bool | str":
        """Return the requests verify= value from credentials.

        Unset or empty → True (system CA bundle).
        'false' (case-insensitive) → False (skip verification).
        Any other value → treated as a path to a CA bundle file.
        """
        raw = (self.credentials.conf("ca_cert") or "").strip()
        if not raw:
            return True
        if raw.lower() == "false":
            return False
        return raw

    def _perform(self, domain: str, validation_name: str, validation: str) -> None:
        fqdn = self._fqdn_from_validation_name(validation_name)
        url = self.credentials.conf("url").rstrip("/")
        token = self.credentials.conf("token")

        resp = requests.post(
            f"{url}/api/self/dns-challenge",
            headers={"Authorization": f"Bearer {token}", "Content-Type": "application/json"},
            json={"fqdn": fqdn, "validation": validation},
            timeout=30,
            verify=self._ssl_verify(),
        )
        if resp.status_code != 201:
            raise errors.PluginError(
                f"Failed to create challenge record for {fqdn}: "
                f"{resp.status_code} {resp.text}"
            )

        logger.debug("Created challenge TXT record id=%s for %s", resp.json().get("id"), fqdn)

    def _cleanup(self, domain: str, validation_name: str, validation: str) -> None:
        fqdn = self._fqdn_from_validation_name(validation_name)
        url = self.credentials.conf("url").rstrip("/")
        token = self.credentials.conf("token")

        resp = requests.delete(
            f"{url}/api/self/dns-challenge",
            headers={"Authorization": f"Bearer {token}", "Content-Type": "application/json"},
            json={"fqdn": fqdn, "validation": validation},
            timeout=30,
            verify=self._ssl_verify(),
        )
        if resp.status_code not in (204, 404):
            raise errors.PluginError(
                f"Failed to delete challenge record for {fqdn}: "
                f"{resp.status_code} {resp.text}"
            )

        logger.debug("Deleted challenge TXT record for %s", fqdn)

    @staticmethod
    def _fqdn_from_validation_name(validation_name: str) -> str:
        """Derive the source FQDN from the _acme-challenge.* validation name.

        Certbot passes _acme-challenge.<hostname>; the DashDDI self-service API
        expects the source A/AAAA record's FQDN instead.
        """
        name = validation_name.rstrip(".")
        prefix = "_acme-challenge."
        if name.startswith(prefix):
            return name[len(prefix):]
        return name
