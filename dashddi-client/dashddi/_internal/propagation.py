"""Wait for challenge TXT records to reach the zone's public nameservers.

DashDDI publishes a challenge record by queuing a push to the DNS servers, so
how long a record takes to appear depends on what else is being pushed - from a
few seconds to over a minute. A fixed sleep either wastes time or fails, so the
authenticator instead asks each of the zone's authoritative nameservers
directly until all of them serve the record, as the CA will.

The nameservers are found through public resolvers, not the host's own: hosts
on the inside of a split-horizon setup resolve them to internal addresses,
which answer from a view that doesn't carry the challenge record at all.
Querying the authoritative servers directly (rather than a recursive resolver)
also avoids being misled by cached NXDOMAIN answers.
"""
from __future__ import annotations

import logging
import time
from dataclasses import dataclass
from typing import Callable, Iterable, Optional

import dns.exception
import dns.message
import dns.name
import dns.query
import dns.rcode
import dns.rdatatype
import dns.resolver

logger = logging.getLogger(__name__)

DEFAULT_RESOLVERS = ("1.1.1.1", "8.8.8.8", "9.9.9.9")
QUERY_TIMEOUT = 5.0


@dataclass(frozen=True)
class Challenge:
    name: str        # _acme-challenge.<fqdn>
    validation: str  # expected TXT value


def _resolver(resolvers: Iterable[str]) -> dns.resolver.Resolver:
    r = dns.resolver.Resolver(configure=False)
    r.nameservers = list(resolvers)
    r.lifetime = 10.0
    return r


def nameserver_addresses(name: str, resolvers: Iterable[str]) -> list[str]:
    """Return the public addresses of the authoritative servers for name's zone."""
    r = _resolver(resolvers)
    zone = dns.resolver.zone_for_name(name, resolver=r)
    addresses: list[str] = []
    for ns in r.resolve(zone, "NS"):
        for rdtype in ("A", "AAAA"):
            try:
                addresses += [a.to_text() for a in r.resolve(ns.target, rdtype)]
            except (dns.resolver.NoAnswer, dns.resolver.NXDOMAIN):
                pass
    if not addresses:
        raise dns.exception.DNSException(f"no nameserver addresses found for zone {zone}")
    return addresses


def serves_record(address: str, challenge: Challenge) -> Optional[bool]:
    """True/False whether the server at address serves the record; None if unreachable."""
    query = dns.message.make_query(challenge.name, dns.rdatatype.TXT)
    try:
        response, _ = dns.query.udp_with_fallback(query, address, timeout=QUERY_TIMEOUT)
    except (dns.exception.Timeout, OSError) as e:
        logger.debug("%s unreachable: %s", address, e)
        return None
    if response.rcode() != dns.rcode.NOERROR:
        return False
    for rrset in response.answer:
        if rrset.rdtype != dns.rdatatype.TXT:
            continue
        for rdata in rrset:
            if b"".join(rdata.strings).decode() == challenge.validation:
                return True
    return False


def wait_for_records(
    challenges: list[Challenge],
    max_wait: float,
    resolvers: Iterable[str] = DEFAULT_RESOLVERS,
    nameservers: Optional[list[str]] = None,
    interval: float = 5.0,
    clock: Callable[[], float] = time.monotonic,
    sleep: Callable[[float], None] = time.sleep,
) -> bool:
    """Poll until every challenge is served by every reachable authoritative server.

    nameservers, if given, overrides discovery. A server that doesn't answer at
    all is left out (an unreachable IPv6 address, say), but at least one must
    answer for each record. Returns False on timeout; raises DNSException if the
    nameservers can't be discovered.
    """
    targets: dict[Challenge, list[str]] = {}
    for c in challenges:
        targets[c] = list(nameservers) if nameservers else nameserver_addresses(c.name, resolvers)
        logger.debug("checking %s on %s", c.name, ", ".join(targets[c]))

    deadline = clock() + max_wait
    pending = dict(targets)
    while True:
        for c, addresses in list(pending.items()):
            answers = [serves_record(a, c) for a in addresses]
            reachable = [a for a in answers if a is not None]
            if reachable and all(reachable):
                del pending[c]
        if not pending:
            return True
        if clock() >= deadline:
            logger.warning(
                "Gave up after %ds waiting for %s to reach every nameserver",
                max_wait, ", ".join(c.name for c in pending),
            )
            return False
        sleep(interval)
