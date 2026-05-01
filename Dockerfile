FROM openemr/openemr:flex

# Copy the clinical copilot module into the container
COPY interface/modules/custom_modules/oe-module-clinical-copilot \
     /var/www/localhost/htdocs/openemr/interface/modules/custom_modules/oe-module-clinical-copilot

# Pre-configure sqlconf.php so openemr.sh skips the full reinstall on every deploy
COPY docker/sqlconf.php /var/www/localhost/htdocs/openemr/sites/default/sqlconf.php

# Auto-enable the copilot module and seed data on every container start
COPY docker/enable-copilot-module.php /var/www/localhost/htdocs/enable-copilot-module.php
COPY docker/seed-data.php /var/www/localhost/htdocs/seed-data.php

# Run module enablement + data seeding in background while openemr.sh starts Apache
CMD ["sh", "-c", "(sleep 10 && php /var/www/localhost/htdocs/enable-copilot-module.php >> /tmp/copilot-enable.log 2>&1 && php /var/www/localhost/htdocs/seed-data.php >> /tmp/seed-data.log 2>&1) & exec ./openemr.sh"]
