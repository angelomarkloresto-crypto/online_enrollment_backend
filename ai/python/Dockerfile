FROM python:3.12-slim

WORKDIR /app/ai/python

COPY ai/python/requirements.txt ./
RUN pip install --no-cache-dir -r requirements.txt

COPY ai/python/ai_engine.py ai/python/api_server.py ai/python/prompt_builder.py ./
COPY ai/prompts/ /app/ai/prompts/

ENV PORT=10000 \
    PYTHONUNBUFFERED=1

EXPOSE 10000

CMD ["python", "api_server.py"]
