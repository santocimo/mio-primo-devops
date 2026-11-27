FROM node:22-alpine AS build

WORKDIR /app
COPY package.json package-lock.json ./
RUN npm ci
COPY angular.json tsconfig.app.json tsconfig.json ./
COPY src/ ./src/
RUN npm run build

FROM nginx:stable-alpine
ENV API_HOST=backend \
    NGINX_ENVSUBST_FILTER=^API_HOST$
COPY nginx.conf /etc/nginx/templates/default.conf.template
COPY --from=build /app/dist/browser/ /usr/share/nginx/html/
