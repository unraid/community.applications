# Enough of Unraid 7.4.2-rc.1.1 to run tests/unraid_memory_limit.php without a server:
# its PHP version and settings, its web files, and the system files CA reads.
# There is no emhttpd, nginx, array or Docker, so it cannot test installing apps.
# scripts/run-memory-test-container.sh builds and runs it.
FROM php:8.4.29-cli

# unraid/webgui tag 7.4.2-rc.1.1. Change the commit and the version together.
ARG WEBGUI_COMMIT=9c1f69f51c7bbe28a061e00196c8b0233aea45b2
ARG UNRAID_VERSION=7.4.2-rc.1.1

RUN set -eu; \
	curl -fsSL --retry 3 -o /tmp/webgui.tar.gz "https://github.com/unraid/webgui/archive/$WEBGUI_COMMIT.tar.gz"; \
	mkdir -p /tmp/webgui; \
	tar -xzf /tmp/webgui.tar.gz -C /tmp/webgui --strip-components=1; \
	cp -a /tmp/webgui/emhttp /usr/local/emhttp; \
	rm -rf /tmp/webgui /tmp/webgui.tar.gz; \
	mkdir -p /boot/config/plugins/community.applications /boot/config/plugins/dynamix /boot/config/plugins/dockerMan \
		/var/local/emhttp/plugins /var/lib/docker /usr/local/emhttp/plugins/community.applications; \
	echo "version=\"$UNRAID_VERSION\"" > /etc/unraid-version; \
	echo "version=\"$UNRAID_VERSION\"" > /var/local/emhttp/var.ini; \
	touch /boot/config/docker.cfg /var/local/emhttp/network.ini /var/local/emhttp/nginx.ini /var/local/emhttp/disks.ini

# From /etc/php.ini and /etc/php.d on Unraid. The webgui defines its own _(), so PHP's must be off.
RUN printf '%s\n' \
	'include_path = ".:/usr/local/emhttp"' \
	'short_open_tag = On' \
	'memory_limit = 256M' \
	'disable_functions = "_"' \
	'max_input_vars = 2000' \
	'display_errors = 0' \
	'log_errors = 1' \
	'error_reporting = E_ALL' \
	> /usr/local/etc/php/conf.d/unraid.ini

ENTRYPOINT ["php", "/unraid_memory_limit.php"]
