FROM node:22-bookworm-slim

ENV NODE_ENV=production
WORKDIR /app/whatsapp-connector

COPY whatsapp-connector/package.json whatsapp-connector/package-lock.json ./
COPY whatsapp-connector/scripts ./scripts
RUN npm ci --omit=dev \
    && npm cache clean --force

COPY whatsapp-connector ./
RUN mkdir -p /app/storage \
    && chown -R node:node /app

USER node
EXPOSE 3333
CMD ["node", "src/server.mjs"]
