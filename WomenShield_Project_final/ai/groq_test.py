import os
from pathlib import Path
from dotenv import load_dotenv
from groq import Groq

load_dotenv(Path(__file__).with_name('.env'))
key = os.getenv('GROQ_API_KEY')
print('key found:', bool(key), '| length:', len(key) if key else 0,
      '| starts with gsk_:', key.startswith('gsk_') if key else False)

try:
    r = Groq(api_key=key).chat.completions.create(
        model=os.getenv('GROQ_MODEL', 'llama-3.3-70b-versatile'),
        messages=[{'role': 'user', 'content': 'Say hi'}])
    print('OK:', r.choices[0].message.content)
except Exception as e:
    print('ERROR TYPE:', type(e).__name__)
    print('ERROR:', e)