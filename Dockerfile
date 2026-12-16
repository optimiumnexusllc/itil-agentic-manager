# ITIL-AGENTIC-MANAGER : image tout-en-un (Apache, PHP, MariaDB, tâches planifiées).
# MariaDB n'est démarré que si DB_HOST est vide ; sinon la base externe indiquée est utilisée.
FROM ubuntu:24.04

LABEL org.opencontainers.image.title="ITIL-AGENTIC-MANAGER" \
      org.opencontainers.image.source="https://github.com/optimiumnexusllc/itil-agentic-manager" \
      org.opencontainers.image.licenses="AGPL-3.0-only"

# Les dépôts d'Ubuntu sont parfois incohérents quelques minutes, le temps d'une synchronisation : nouvel essai
RUN for i in 1 2 3 4 5 6; do \
      apt-get update && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends \
      apache2 libapache2-mod-php8.3 \
      php8.3-cli php8.3-mysql php8.3-soap php8.3-xml php8.3-mbstring php8.3-gd php8.3-curl \
      php8.3-zip php8.3-ldap php8.3-intl php8.3-apcu \
      mariadb-server mariadb-client graphviz fonts-dejavu-core \
      poppler-utils snmp python3-paramiko ieee-data iproute2 iputils-ping \
      supervisor rsync curl openssl ca-certificates tini tzdata \
      && break; [ $i != 6 ] || exit 1; rm -rf /var/lib/apt/lists/*; sleep $((i * 30)); done \
 && rm -rf /var/lib/apt/lists/* /var/lib/mysql/* /etc/apache2/sites-enabled/* /var/www/html \
 && a2enmod -q rewrite headers ssl expires remoteip \
 && install -d -o mysql -g mysql /run/mysqld \
 && install -d -o www-data -g www-data -m 700 /var/lib/itil

COPY deploy/php.ini /etc/php/8.3/apache2/conf.d/99-itil.ini
COPY deploy/php.ini /etc/php/8.3/cli/conf.d/99-itil.ini
COPY deploy/mariadb.cnf /etc/mysql/mariadb.conf.d/99-itil.cnf
COPY deploy/apache.conf /etc/apache2/sites-available/itil.conf
COPY deploy/supervisord.conf /etc/supervisor/itil.conf
COPY deploy/ /opt/itil/deploy/
COPY LICENSE NOTICE /opt/itil/
COPY os/console/profile.sh /etc/profile.d/itil.sh
# Code de référence : recopié vers le volume applicatif au premier démarrage et à chaque nouvelle version
COPY app/ /opt/itil/app/

# Les CSS livrées sont plus récentes que leurs sources SCSS : elles ne doivent pas être recompilées à l'exécution
RUN chmod 755 /opt/itil/deploy/*.sh \
 && find /opt/itil/app -name '*.css' -exec touch {} + \
 && ln -s /opt/itil/deploy/admin.sh /usr/local/bin/itil-admin \
 && a2ensite -q itil \
 && echo '. /etc/profile.d/itil.sh' >> /etc/bash.bashrc \
 && md5sum /opt/itil/app/manifest.xml | cut -d' ' -f1 > /opt/itil/RELEASE

VOLUME ["/var/www/itil", "/var/lib/mysql"]
EXPOSE 80 443
HEALTHCHECK --interval=30s --timeout=10s --start-period=15m --retries=3 \
  CMD curl -fsS http://127.0.0.1:8081/webservices/status.php | grep -q '"RUNNING"'

ENTRYPOINT ["/usr/bin/tini", "--", "/opt/itil/deploy/entrypoint.sh"]
