FROM debian:bookworm-slim

RUN apt-get update \
    && printf '%s\n' 'postfix postfix/main_mailer_type select No configuration' | debconf-set-selections \
    && DEBIAN_FRONTEND=noninteractive apt-get install -y --no-install-recommends postfix postfix-pcre ca-certificates \
    && touch /etc/postfix/main.cf \
    && cp /etc/postfix/master.cf /usr/local/share/grupizo-postfix-master.cf \
    && rm -rf /var/lib/apt/lists/*

COPY entrypoint.sh /usr/local/bin/grupizo-postfix
RUN chmod 0755 /usr/local/bin/grupizo-postfix

ENTRYPOINT ["grupizo-postfix"]
