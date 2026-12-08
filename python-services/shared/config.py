from pydantic_settings import BaseSettings
from functools import lru_cache


class Settings(BaseSettings):
    # Database
    database_url: str = "mysql+pymysql://sail:password@mysql:3306/rswitch"
    async_database_url: str = "mysql+aiomysql://sail:password@mysql:3306/rswitch"

    # Redis
    redis_url: str = "redis://redis:6379/0"

    # Live-listen browser tokens (shared with Laravel's LISTEN_TOKEN_SECRET)
    listen_token_secret: str = ""

    # FreeSWITCH (replaces Asterisk). Inbound ESL is used by the trunk-leg listener;
    # FreeSWITCH connects OUT to engine_esl_host:engine_esl_port for every call.
    fs_esl_host: str = "freeswitch"
    fs_esl_port: int = 8021
    fs_esl_password: str = "ClueCon"
    fs_domain: str = "rswitch.local"
    fs_xml_secret: str = ""
    engine_esl_host: str = "127.0.0.1"
    engine_esl_port: int = 8084
    # Where FreeSWITCH reaches the engine's ESL server (originated broadcast calls).
    engine_esl_addr: str = "127.0.0.1:8084"
    # Voice broadcast files (8 kHz WAV), written by Laravel, read by FreeSWITCH.
    voice_path: str = "/var/spool/rswitch/voicebroadcast"
    recording_path: str = "/var/spool/rswitch/recording"
    sounds_path: str = "/usr/share/freeswitch/sounds/rswitch"
    # Live listening: FreeSWITCH streams call audio to <engine_ws_base>/ws/fs-audio/<id>.
    # An empty secret refuses every stream.
    listen_stream_secret: str = ""
    engine_ws_base: str = "ws://127.0.0.1:8001"

    # Longest any call may last, in seconds (env MAX_CALL_SECONDS); 0 = no limit.
    # Prepaid calls get the lower of this and what the balance pays for.
    max_call_seconds: int = 7200

    # App
    debug: bool = False
    log_level: str = "info"

    # Rate cache
    rate_trie_ttl: int = 300  # seconds
    rate_cache_ttl: int = 300  # seconds

    class Config:
        env_file = ".env"
        # Unknown .env keys (e.g. ASTERISK_AMI_* left on servers migrated from
        # Asterisk) must not stop the engine: pydantic-settings forbids them by default.
        extra = "ignore"


@lru_cache
def get_settings() -> Settings:
    return Settings()
