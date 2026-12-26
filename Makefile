# Build with the official opnsense/plugins tooling: place this directory at
# <plugins checkout>/net-mgmt/qos-manager and run "make package" there.
# Without a plugins checkout (for example on an offline firewall), use
# tools/build-pkg.sh, which reads the same variables from this file.

PLUGIN_NAME=		qos-manager
PLUGIN_VERSION=		2.0.1
PLUGIN_REVISION=	0
PLUGIN_COMMENT=		Traffic priorities, adaptive shaping and per-device gateway routing
PLUGIN_NO_ABI=		yes
PLUGIN_MAINTAINER=	https://github.com/serafearz/opnsense-qos-manager/issues
PLUGIN_WWW=		https://github.com/serafearz/opnsense-qos-manager
PLUGIN_LICENSE=		BSD2CLAUSE

.include "../../Mk/plugins.mk"
