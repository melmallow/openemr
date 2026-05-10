# --- Stage 1: Build the Patient Dashboard SPA ---
FROM node:20-alpine AS spa-build
WORKDIR /spa
COPY patient-dashboard-spa/package*.json ./
RUN npm ci
COPY patient-dashboard-spa/ .

# Build args for SPA configuration
ARG VITE_FHIR_BASE=/apis/default/fhir
ARG VITE_REST_BASE=/apis/default/api
ARG VITE_OIDC_ISSUER=
ARG VITE_OIDC_CLIENT_ID
ARG VITE_OIDC_EMBEDDED_CLIENT_ID
ARG VITE_BASE_PATH=/patient-dashboard/

ENV VITE_FHIR_BASE=${VITE_FHIR_BASE}
ENV VITE_REST_BASE=${VITE_REST_BASE}
ENV VITE_OIDC_ISSUER=${VITE_OIDC_ISSUER}
ENV VITE_OIDC_CLIENT_ID=${VITE_OIDC_CLIENT_ID}
ENV VITE_OIDC_EMBEDDED_CLIENT_ID=${VITE_OIDC_EMBEDDED_CLIENT_ID}
ENV VITE_BASE_PATH=${VITE_BASE_PATH}

RUN npm run build

# --- Stage 2: OpenEMR application ---
FROM openemr/openemr:flex

# Copy the clinical copilot module into the container
COPY interface/modules/custom_modules/oe-module-clinical-copilot \
     /var/www/localhost/htdocs/openemr/interface/modules/custom_modules/oe-module-clinical-copilot

# Overlay customized OpenEMR files onto the base image
COPY interface/main/tabs/js/tabs_view_model.js /var/www/localhost/htdocs/openemr/interface/main/tabs/js/tabs_view_model.js
COPY interface/main/main_screen.php /var/www/localhost/htdocs/openemr/interface/main/main_screen.php
COPY interface/session_bridge.php /var/www/localhost/htdocs/openemr/interface/session_bridge.php
COPY interface/new/new_comprehensive.php /var/www/localhost/htdocs/openemr/interface/new/new_comprehensive.php
COPY interface/new/new_comprehensive_save.php /var/www/localhost/htdocs/openemr/interface/new/new_comprehensive_save.php
COPY interface/new/new_patient_save.php /var/www/localhost/htdocs/openemr/interface/new/new_patient_save.php
COPY interface/new/new_search_popup.php /var/www/localhost/htdocs/openemr/interface/new/new_search_popup.php
COPY templates/patient_finder/finder.html.twig /var/www/localhost/htdocs/openemr/templates/patient_finder/finder.html.twig

# Copy the Patient Dashboard SPA into the webroot
COPY --from=spa-build /spa/dist/ /var/www/localhost/htdocs/openemr/patient-dashboard/
COPY patient-dashboard-spa/.htaccess /var/www/localhost/htdocs/openemr/patient-dashboard/.htaccess

# Pre-configure sqlconf.php so openemr.sh skips the full reinstall on every deploy
COPY docker/sqlconf.php /var/www/localhost/htdocs/openemr/sites/default/sqlconf.php

# Auto-enable the copilot module and seed data on every container start
COPY docker/enable-copilot-module.php /var/www/localhost/htdocs/enable-copilot-module.php
COPY docker/seed-data.php /var/www/localhost/htdocs/seed-data.php

# OAuth client registration for embedded SPA
COPY docker/register-embedded-oauth-client.php /var/www/localhost/htdocs/register-embedded-oauth-client.php

# Run module enablement, data seeding, and OAuth client registration in background while openemr.sh starts Apache
CMD ["sh", "-c", "(sleep 10 && php /var/www/localhost/htdocs/enable-copilot-module.php >> /tmp/copilot-enable.log 2>&1 && php /var/www/localhost/htdocs/seed-data.php >> /tmp/seed-data.log 2>&1 && php /var/www/localhost/htdocs/register-embedded-oauth-client.php >> /tmp/oauth-client.log 2>&1) & exec ./openemr.sh"]
