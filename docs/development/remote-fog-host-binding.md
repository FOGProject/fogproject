# Explicit Remote FOG host binding

A manual Apply conflict can be resolved by explicitly binding one existing host to a verified source host. The administrator compares both hosts, including their MAC addresses, system UUID and serial number. At least one approved MAC address must match on both hosts. A pending host must be approved first. A UUID or serial difference requires acknowledgment. The source server, confirmed pairing, and both records must still match the comparison when the administrator confirms.

Binding changes export ownership and preserves the local host and MAC rows. The next Apply handles source-only MACs under its existing conflict rules. A separate audited release restores local ownership. The Remote FOG page can also release a host whose pairing was deleted. Both operations require Remote FOG edit and host edit within the destination site scope.
