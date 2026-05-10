FROM node:20-alpine AS build
WORKDIR /app
COPY package*.json ./
RUN npm ci
COPY . .
ARG VITE_FHIR_BASE=/apis/default/fhir
ARG VITE_REST_BASE=/apis/default/api
ARG VITE_OIDC_ISSUER=
ARG VITE_OIDC_CLIENT_ID
RUN npm run build

FROM nginx:alpine
COPY --from=build /app/dist /usr/share/nginx/html
COPY nginx.conf /etc/nginx/nginx.conf.template
# Only substitute PORT and OPENEMR_BACKEND, preserving nginx variables like $uri
CMD ["/bin/sh", "-c", "envsubst '${PORT} ${OPENEMR_BACKEND}' < /etc/nginx/nginx.conf.template > /etc/nginx/conf.d/default.conf && exec nginx -g 'daemon off;'"]
