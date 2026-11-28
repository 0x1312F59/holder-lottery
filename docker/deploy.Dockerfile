# Compiles the contracts at build time; at run time deploys them to the local chain once.
FROM ghcr.io/foundry-rs/foundry:v1.10.1
WORKDIR /app
COPY --chown=foundry:foundry contracts ./contracts
COPY --chown=foundry:foundry docker/deploy.sh ./deploy.sh
RUN mkdir -p deployments && cd contracts && forge build
ENTRYPOINT ["sh", "/app/deploy.sh"]
